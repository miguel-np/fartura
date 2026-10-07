# Navegación y discovery de Fartura (#139)

## Objetivo

La navegación debe mantener una arquitectura mental estable entre descubrimiento, búsqueda, receta y espacio personal, tanto en escritorio como en móvil.

## Contrato de navegación

- Inicio es la entrada de discovery.
- Explorar representa el catálogo y la búsqueda.
- Buscar aparece donde ayuda a iniciar o continuar una tarea y no sustituye la navegación primaria.
- Favoritos, Colecciones y Perfil pertenecen al espacio personal autenticado; las personas anónimas reciben una entrada útil a acceso en lugar de enlaces muertos.
- Más contiene acciones secundarias, editoriales y administrativas.
- En móvil, la navegación persistente es Inicio | Explorar | Favoritos | Perfil.
- Una receta pertenece al contexto de Explorar en la navegación móvil; no marca Inicio simultáneamente.

## Continuidad de contexto

Los enlaces a una receta desde Home, resultados de búsqueda y recetas relacionadas incluyen un parámetro `from` con la URL interna desde la que se abrió la receta.

La ficha de receta:

- conserva ese contexto en el CTA de vuelta;
- distingue el retorno desde resultados de búsqueda del retorno al discovery;
- acepta únicamente rutas internas con prefijo `/es` o `/gl`;
- muestra breadcrumbs Inicio → Explorar → receta como orientación adicional.

Las acciones de favorito ya utilizan la URL actual como retorno, por lo que no se crea un segundo mecanismo paralelo.

## Discovery y ranking

Home combina discovery pasivo (últimas, más valoradas y diferentes) con búsqueda explícita. #139 no introduce una lógica de ranking paralela: el ranking y las recomendaciones evolucionables permanecen en #125, y la medición permanece en #124.

## Búsqueda

Los puntos de entrada de búsqueda mantienen autocomplete y estados de vacío/error. Cuando existe una consulta, la página ofrece una acción de Nueva búsqueda para reiniciar el recorrido sin depender del botón atrás del navegador.

## Verificación

La cobertura funcional verifica que las rutas de discovery conservan el origen al abrir una receta y que la arquitectura móvil diferencia Inicio de Explorar en una receta. El CI debe validar además Twig, análisis estático, pruebas funcionales y E2E existentes.
