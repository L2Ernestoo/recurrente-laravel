# Publicación del SDK

Cada versión pública debe tener una entrada fechada en [CHANGELOG.md](CHANGELOG.md) y notas en GitHub. Si cambia un flujo existente o hay pasos de adopción, añade la sección correspondiente en [UPGRADE.md](UPGRADE.md) y enlázala desde las notas de la versión. Mantén los ejemplos del [README](README.md) alineados con la versión en que están disponibles.

## Preparar la versión

1. Elige la versión según [SemVer](https://semver.org/lang/es/). Usa un parche para correcciones compatibles, una menor para API pública nueva y compatible, y una mayor para cambios incompatibles en firmas o contratos existentes.
2. Revisa firmas públicas, argumentos con nombre, configuración, formas de los payloads y excepciones. Incluye pruebas de regresión para los comportamientos que usan las versiones anteriores.
3. Ejecuta `composer validate --strict` desde una copia limpia del repositorio y `composer test`. Espera los resultados de la matriz de GitHub Actions.
4. Para cambios en pagos o webhooks, verifica en Sandbox el flujo afectado. Registra en el PR el ambiente, los recorridos probados y cualquier escenario pendiente de confirmación. Usa [la guía de prueba de Recurrente](https://docs.recurrente.com/guias-espanol/comenzar/primer-pago-de-prueba).
5. Revisa el changelog, la guía de actualización y los ejemplos con el diff. Usa la fecha de publicación efectiva para cerrar la entrada que está sin publicar.

## Publicar y verificar

1. Integra el cambio revisado en `master`. Crea un tag nuevo `vX.Y.Z` sobre el commit exacto de publicación y crea su versión en GitHub con el resumen de cambios, la guía de actualización si aplica y los resultados relevantes.
2. Confirma en Packagist que `l2ernestoo/recurrente-laravel` ofrece el tag y que su referencia apunta al mismo commit. Verifica una instalación limpia con la versión exacta y, si aplica, la actualización de un proyecto que usa la versión anterior.
3. Para sitios activos, valida primero en staging y despliega de forma gradual. Conserva el `composer.lock` anterior para poder revertir el despliegue de la aplicación. Si una versión requiere corregirse, publica otro tag con la versión siguiente. [Inmutabilidad de versiones en Packagist](https://packagist.org/about/version-immutability)
