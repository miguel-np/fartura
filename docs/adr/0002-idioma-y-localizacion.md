# ADR-0002 — Español como idioma principal y gallego preparado

## Estado

Aceptado. La interfaz actual habilita español y gallego. Consulta la [guía de traducciones](../internationalization.md).

## Decisión

El contenido y la interfaz se diseñan con español como idioma inicial y arquitectura de traducción preparada para gallego.

## Consecuencia

No se concatenan textos de usuario en código; se usan catálogos de traducción y contenido localizado donde el dominio lo requiera.

El idioma de la interfaz y el idioma del contenido de una receta son conceptos independientes. El locale de la interfaz se utiliza para traducir la navegación y para priorizar qué traducción mostrar cuando existe; nunca actúa como filtro de visibilidad del catálogo público. Una receta puede mostrarse en su idioma original dentro de una interfaz en otro idioma.

Las URLs canónicas siguen representando el idioma del contenido. Cuando una receta de otro idioma se consulta desde una interfaz diferente, el acceso conserva la interfaz mediante un parámetro de contenido y mantiene como canonical la URL pública de su idioma de contenido.
