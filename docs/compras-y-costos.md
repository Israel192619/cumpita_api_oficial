# Publicación de Compras y costos

Los pedidos, el diario de inventario y el historial de pagos requieren el backend y las migraciones juntos. El código anterior no escribe en el diario. Evitar mezclar versiones en procesos de ventas, tareas o trabajadores de cola.

## Preparación

1. Ensayar con una copia de la base en el mismo motor y versión que producción. Comparar los saldos de caja, las existencias y costos por producto y variante. Verificar que la cuenta de prueba tiene permiso de administración y una caja propia o compartida aceptada.
2. Registrar versiones actuales de ambos proyectos y conservar sus artefactos. En una ventana sin operaciones, pausar escrituras y colas, hacer una copia consistente de la base completa, guardar su ubicación y comprobar que restaura en una base aislada.
3. Revisar `php artisan migrate:status`. Desde la nueva versión de la API aplicar solo los archivos pendientes de esta lista, en orden.

```sh
php artisan migrate --force --path=database/migrations/2026_12_28_120000_add_calculo_costos_to_productos.php
php artisan migrate --force --path=database/migrations/2026_12_30_000000_create_pedidos_compra.php
php artisan migrate --force --path=database/migrations/2026_12_30_010000_create_proveedores.php
php artisan migrate --force --path=database/migrations/2026_12_30_020000_add_importes_to_compras.php
php artisan migrate --force --path=database/migrations/2026_12_30_030000_control_compras.php
```

4. Activar API y web, actualizar la caché de rutas si está habilitada y reiniciar los trabajadores. Comprobar el acceso administrativo, la denegación a roles sin autorización, la carga de Compras, el inventario y la rentabilidad antes de reanudar operaciones.
5. Vigilar errores HTTP, bloqueos y latencia de ventas y recepciones. Conciliar la primera factura real contra su total, el cambio de stock y el movimiento de efectivo. Los pagos por QR y transferencia son registros manuales. Los créditos se utilizan con el mismo proveedor.

## Reversión

Si aún no hubo escrituras, restaurar ambas versiones y la copia verificada manteniendo las escrituras pausadas. Si hubo operaciones, conservar otra copia del estado actual y conciliar los movimientos antes de restaurar o reparar. No eliminar tablas de historial ni ejecutar una reversión global sobre datos de trabajo. Las recepciones anteriores sin secuencia comprobable solo admiten consulta y liquidación financiera. Una interrupción del diario requiere comprobar la continuidad del inventario antes de permitir nuevas correcciones.

## Casos de control en pruebas

- Crear un pendiente y abonar sin cambiar stock. Recibir una vez y comprobar que un reintento conserva la cantidad.
- Reemplazar una línea, simular el cambio y efectuar una venta concurrente. La confirmación obsoleta debe fallar sin escrituras parciales.
- Verificar que una venta conserva su costo original y el informe usa el costo revisado. Una devolución física sale al promedio vigente y genera un abono proporcional al importe original.
- Comprobar un pago desde caja, crédito usado en otro pedido y reembolso en una caja abierta distinta. Los cierres previos deben permanecer intactos.
- Al cumplirse 30 días desde la recepción, bloquear cambios de mercadería y mantener disponibles pagos y reembolsos.
