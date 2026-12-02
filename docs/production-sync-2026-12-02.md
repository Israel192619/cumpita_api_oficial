# Sincronización con producción · 2026-12-02

Se comparó el código de /var/www/tonito/backend por SSH en modo de solo lectura. Los 223 archivos revisados coinciden con la copia local. Este commit incorpora únicamente código y migraciones contrastados, y pruebas locales aprobadas. No despliega, no ejecuta migraciones y no incluye configuración privada.

Validación completa: 210 pruebas aprobadas y 2 fallidas (1545 aserciones), ambas en tests/Unit/ServicioControllerTest.php: historial datos_anterior nulo en la entrega completa y columna descuento_tipo ausente en la base SQLite de esa prueba. Ese archivo local se conserva fuera del commit para revisión. No se modificó el comportamiento para adaptar las pruebas.

Los cambios originales y todo el historial se respaldaron fuera del repositorio antes de editar el índice. Los archivos .before/.backup y la configuración privada no forman parte de esta sincronización.
