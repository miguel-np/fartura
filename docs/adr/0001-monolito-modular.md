# ADR-0001 — Monolito modular

## Estado

Aceptado.

## Contexto

Fartura necesita crecer en dominio y tráfico sin asumir inicialmente el coste operativo de sistemas distribuidos.

## Decisión

Symfony como monolito modular con módulos de dominio explícitos y capas internas.

## Consecuencias

Positivas: despliegue sencillo, transacciones locales y debugging más directo.

Restricciones: los límites deben protegerse con tooling y no se extraen servicios sin una razón medible.

## Revisión

Revisar ante necesidades persistentes de escalado independiente, aislamiento de fallos o despliegue desacoplado.
