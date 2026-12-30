<?php

use App\Http\Controllers\Auth\AuthController;
use App\Http\Controllers\Auth\TvAuthController;
use App\Http\Controllers\AjusteStockController;
use App\Http\Controllers\Auth\ReestablecerContrasenaController;
use App\Http\Controllers\CategoriaController;
use App\Http\Controllers\CajaController;
use App\Http\Controllers\EstacionTrabajoController;
use App\Http\Controllers\GastoCajaController;
use App\Http\Controllers\ClienteController;
use App\Http\Controllers\CocinaController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\HistorialCambioOrdenController;
use App\Http\Controllers\MesaController;
use App\Http\Controllers\ModificadorController;
use App\Http\Controllers\MovimientoCajaController;
use App\Http\Controllers\OrdenController;
use App\Http\Controllers\OrdenAdicionalController;
use App\Http\Controllers\PagoOrdenController;
use App\Http\Controllers\ProductoController;
use App\Http\Controllers\RoleController;
use App\Http\Controllers\ReservaStockController;
use App\Http\Controllers\ReporteController;
use App\Http\Controllers\ServicioController;
use App\Http\Controllers\SolicitudPreordenController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\WebPushSubscriptionController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::get('/user', function (Request $request) {
    return $request->user();
})->middleware('auth:sanctum');

Route::get('/', function () {
    return response()->json(['message' => 'Hello world!']);
});

Route::get('servicio/miniaturas/{archivo}', \App\Http\Controllers\ServicioMiniaturaController::class)
    ->where('archivo', '[A-Za-z0-9_-]+\.(?i:jpe?g|png|webp)');

Route::post('/register', [AuthController::class, 'register']);
Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:10,1');
Route::post('auth/tv/login', [TvAuthController::class, 'login'])->middleware('throttle:10,1');
Route::post('auth/tv/refresh', [TvAuthController::class, 'refresh'])->middleware('throttle:30,1');
Route::post('auth/tv/logout', [TvAuthController::class, 'logout'])->middleware('throttle:30,1');
Route::post('/olvide-mi-contrasena', [ReestablecerContrasenaController::class, 'olvideMiContrasena']);
Route::post('/reestablecer-contrasena', [ReestablecerContrasenaController::class, 'reestablecerContrasena']);

Route::prefix('publico')->middleware('throttle:120,1')->group(function () {
    Route::get('catalogo-preorden', [SolicitudPreordenController::class, 'catalogo']);
    Route::get('clientes/por-telefono', [SolicitudPreordenController::class, 'clientePorTelefono'])->middleware('throttle:60,1');
    Route::post('solicitudes-preorden', [SolicitudPreordenController::class, 'store'])->middleware('throttle:6,1');
    Route::get('solicitudes-preorden/{codigo}', [SolicitudPreordenController::class, 'show']);
});

Route::middleware('jwt')->group(function () {
    Route::get('diagnostico', [\App\Http\Controllers\DiagnosticoController::class, 'index'])
        ->middleware(['access:diagnostico', 'throttle:60,1,diagnostico-lectura-']);
    Route::post('diagnostico/incidencias', [\App\Http\Controllers\DiagnosticoController::class, 'incidencia'])
        ->middleware('throttle:8,1,diagnostico-incidencia-');
    Route::get('configuracion', [\App\Http\Controllers\ConfiguracionController::class, 'show']);
    Route::put('configuracion', [\App\Http\Controllers\ConfiguracionController::class, 'update'])->middleware('access:admin');
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::get('/me', [AuthController::class, 'getUser']);
    Route::post('/me/profile', [AuthController::class, 'updateUser']);
    Route::get('web-push/public-key', [WebPushSubscriptionController::class, 'publicKey']);
    Route::post('web-push/subscriptions', [WebPushSubscriptionController::class, 'store']);
    Route::delete('web-push/subscriptions', [WebPushSubscriptionController::class, 'destroy']);

    Route::middleware('access:admin')->group(function () {
        Route::post('diagnostico/soporte', [\App\Http\Controllers\DiagnosticoController::class, 'prepararSoporte'])->middleware('throttle:6,1,diagnostico-soporte-');
        Route::post('diagnostico/avisos/estado', [\App\Http\Controllers\DiagnosticoController::class, 'estadoAvisos'])->middleware('throttle:30,1,diagnostico-avisos-estado-');
        Route::post('diagnostico/avisos', [\App\Http\Controllers\DiagnosticoController::class, 'avisos'])->middleware('throttle:4,1,diagnostico-avisos-');
        Route::delete('diagnostico/avisos', [\App\Http\Controllers\DiagnosticoController::class, 'desactivarAvisos'])->middleware('throttle:4,1,diagnostico-avisos-');
        Route::get('auth/tv/devices', [TvAuthController::class, 'index']);
        Route::delete('auth/tv/devices/{device}', [TvAuthController::class, 'destroy']);
        Route::get('servicio/logros', [\App\Http\Controllers\ServicioLogrosAdminController::class, 'index']);
        Route::get('dashboard', [DashboardController::class, 'index']);
        Route::get('dashboard/actividad', [DashboardController::class, 'actividad']);
        Route::get('reportes/ventas', [ReporteController::class, 'ventas']);
        Route::get('reportes/productos', [ReporteController::class, 'productos']);
        Route::get('reportes/rentabilidad', [ReporteController::class, 'rentabilidad']);
        Route::get('proveedores/{proveedor}/productos', [\App\Http\Controllers\ProveedorController::class, 'productos']);
        Route::apiResource('proveedores', \App\Http\Controllers\ProveedorController::class)
            ->only(['index', 'store', 'update'])->parameters(['proveedores' => 'proveedor']);
        Route::prefix('pedidos-compra')->controller(\App\Http\Controllers\CompraController::class)->group(function () {
            Route::get('/', 'index');
            Route::post('/', 'crear');
            Route::get('cajas', 'cajas');
            Route::get('{pedido}/historial', 'historial')->whereUuid('pedido');
            Route::get('{pedido}/creditos', 'creditos')->whereUuid('pedido');
            Route::post('{pedido}/pagos', 'pagar')->whereUuid('pedido');
            Route::post('{pedido}/devoluciones', 'devolver')->whereUuid('pedido');
            Route::post('{pedido}/simular', 'simular')->whereUuid('pedido');
            Route::patch('{pedido}', 'actualizar')->whereUuid('pedido');
        });
        Route::get('costos-productos', [\App\Http\Controllers\CosteoProductoController::class, 'index']);
        Route::get('costos-productos/{producto}', [\App\Http\Controllers\CosteoProductoController::class, 'show']);
        Route::put('costos-productos/{producto}/calculo', [\App\Http\Controllers\CosteoProductoController::class, 'calculo']);
        Route::put('costos-productos/{producto}', [\App\Http\Controllers\CosteoProductoController::class, 'configurar']);
        Route::put('costos-productos/{producto}/opciones/{opcion}', [\App\Http\Controllers\CosteoProductoController::class, 'configurarOpcion']);
        Route::post('costos-productos/{producto}/compras', [\App\Http\Controllers\CosteoProductoController::class, 'recibir']);
        Route::get('reportes/caja', [ReporteController::class, 'caja']);
        Route::apiResource('roles', RoleController::class);
        Route::apiResource('users', UserController::class);
        Route::apiResource('estaciones-trabajo', EstacionTrabajoController::class);
        Route::put('modificador-opciones/{opcion}/costo', [\App\Http\Controllers\CosteoProductoController::class, 'configurarCostoModificador']);
        Route::apiResource('modificadores', ModificadorController::class);
        Route::apiResource('categorias', CategoriaController::class)->except(['index', 'show']);
        Route::get('productos-excel/catalogo', [\App\Http\Controllers\ProductoImportController::class, 'catalogo']);
        Route::post('productos-excel/preview', [\App\Http\Controllers\ProductoImportController::class, 'preview'])->middleware('throttle:10,1');
        Route::post('productos-excel/confirmar', [\App\Http\Controllers\ProductoImportController::class, 'confirmar'])->middleware('throttle:10,1');
        Route::apiResource('productos', ProductoController::class)->except(['index', 'show']);
        Route::get('ajustes-stock', [AjusteStockController::class, 'index']);
        Route::post('ajustes-stock/masivo', [AjusteStockController::class, 'storeBulk']);
        Route::post('ajustes-stock/{ajuste}/revertir', [AjusteStockController::class, 'revertir']);
        // El formulario de edición consulta GET /mesas/{mesa}; no excluir show.
        Route::put('mesas-plano', [MesaController::class, 'actualizarPlano']);
        Route::apiResource('mesas', MesaController::class)->except(['index']);
    });

    Route::middleware('access:captura-preorden')->group(function () {
        Route::get('solicitudes-preorden', [SolicitudPreordenController::class, 'index']);
        Route::post('solicitudes-preorden/{orden}/aceptar', [SolicitudPreordenController::class, 'aceptar']);
        Route::post('solicitudes-preorden/{orden}/rechazar', [SolicitudPreordenController::class, 'rechazar']);
        Route::post('solicitudes-preorden/{orden}/reactivar', [SolicitudPreordenController::class, 'reactivar']);
        Route::get('solicitudes-preorden/{orden}/disponibilidad', [SolicitudPreordenController::class, 'disponibilidad']);
        Route::get('categorias', [CategoriaController::class, 'index']);
        Route::get('categorias/{categoria}', [CategoriaController::class, 'show']);
        Route::get('productos', [ProductoController::class, 'index']);
        Route::get('productos/{producto}', [ProductoController::class, 'show']);
        Route::get('mesas', [MesaController::class, 'index']);
        Route::get('clientes/search', [ClienteController::class, 'search']);
        Route::post('clientes', [ClienteController::class, 'store']);
        Route::post('ordenes', [OrdenController::class, 'store']);
        Route::get('ordenes/{orden}', [OrdenController::class, 'show']);
        Route::match(['put', 'patch'], 'ordenes/{orden}', [OrdenController::class, 'update']);
        Route::post('reservas-stock/sincronizar', [ReservaStockController::class, 'sincronizar']);
        Route::delete('reservas-stock', [ReservaStockController::class, 'liberar']);
    });

    Route::middleware('access:pos')->group(function () {
        Route::get('pos/ordenes-resumen', [OrdenController::class, 'resumenPos']);
        Route::post('productos/{producto}/stock-adjust', [ProductoController::class, 'ajustarStock']);
        Route::post('ajustes-stock', [AjusteStockController::class, 'store']);
        Route::post('ajustes-stock/lote', [AjusteStockController::class, 'storeBatch']);
        Route::apiResource('clientes', ClienteController::class)->except(['store']);
        Route::get('ordenes/{orden}/historial', [HistorialCambioOrdenController::class, 'index']);
        Route::get('ordenes/{orden}/cancelacion-info', [OrdenController::class, 'informacionCancelacion']);
        Route::post('ordenes/{orden}/cancelar-venta', [OrdenController::class, 'cancelarVenta']);
        Route::post('ordenes/{orden}/activar-preorden', [OrdenController::class, 'activarPreorden']);
        Route::post('ordenes/{orden}/corregir-llegada', [OrdenController::class, 'corregirLlegadaPreorden']);
        Route::patch('ordenes/{orden}/delivery-cambio', [OrdenController::class, 'prepararCambioDelivery']);
        Route::patch('ordenes/{orden}/mesa', [OrdenController::class, 'asignarMesaRapida']);
        Route::patch('ordenes/{orden}/destino', [OrdenController::class, 'cambiarDestinoRapido']);
        Route::apiResource('ordenes', OrdenController::class)->only(['index', 'destroy']);
        Route::post('pagos-ordenes/dividido', [PagoOrdenController::class, 'storeDividido']);
        Route::patch('pagos-ordenes/{pago}/metodo', [PagoOrdenController::class, 'corregirMetodo']);
        Route::apiResource('pagos-ordenes', PagoOrdenController::class);
    });

    Route::middleware('access:kds')->group(function () {
        Route::get('cocina/pedidos', [CocinaController::class, 'pedidos']);
        Route::patch('cocina/detalles/{detalle}', [CocinaController::class, 'actualizarDetalle']);
        Route::get('kds/pedidos', [CocinaController::class, 'pedidos']);
        Route::get('kds/preordenes-proximas', [CocinaController::class, 'preordenesProximas']);
        Route::patch('kds/detalles/{detalle}', [CocinaController::class, 'actualizarDetalle']);
        Route::patch('kds/detalles', [CocinaController::class, 'actualizarDetalles']);
        Route::post('kds/sesion', [CocinaController::class, 'registrarSesion']);
        Route::post('kds/productos/{producto}/stock-preparado', [CocinaController::class, 'registrarStockPreparado']);
    });

    Route::middleware('access:caja')->group(function () {
        Route::get('cajas/actual', [CajaController::class, 'actual']);
        Route::get('cajas/invitacion-pendiente', [CajaController::class, 'invitacionPendiente']);
        Route::post('cajas/{caja}/invitacion/aceptar', [CajaController::class, 'aceptarInvitacion']);
        Route::post('cajas/{caja}/invitacion/rechazar', [CajaController::class, 'rechazarInvitacion']);
        Route::delete('cajas/{caja}/salir', [CajaController::class, 'salir']);
        Route::post('cajas/abrir', [CajaController::class, 'abrir']);
        Route::post('cajas/{caja}/cerrar', [CajaController::class, 'cerrar']);
        Route::get('cajas/{caja}/usuarios-disponibles', [CajaController::class, 'usuariosDisponibles']);
        Route::put('cajas/{caja}/usuarios', [CajaController::class, 'actualizarUsuarios']);
        Route::apiResource('cajas', CajaController::class)->only(['index', 'show', 'update', 'destroy']);
        Route::post('movimientos-caja/{movimiento}/anular', [MovimientoCajaController::class, 'anular']);
        Route::apiResource('movimientos-caja', MovimientoCajaController::class)->only(['index', 'store']);
        Route::post('gastos-caja/{gasto}/anular', [GastoCajaController::class, 'anular']);
        Route::apiResource('gastos-caja', GastoCajaController::class)->only(['index', 'store']);
    });

    Route::middleware('access:despacho')->group(function () {
        Route::get('/acceso-rapido/meseros', [AuthController::class, 'meserosAccesoRapido'])->middleware('throttle:30,1');
        Route::post('/acceso-rapido/pin', [AuthController::class, 'loginPin'])->middleware('throttle:10,1');
    });

    Route::middleware('access:servicio')->group(function () {
        Route::prefix('servicio/delivery')->group(function () {
            Route::get('/', [\App\Http\Controllers\TableroDeliveryController::class, 'index']);
            Route::post('ubicaciones', [\App\Http\Controllers\TableroDeliveryController::class, 'crearUbicacion']);
            Route::post('cobros-sin-conexion', [PagoOrdenController::class, 'guardarCobroDeliveryOffline']);
            Route::post('sincronizar', [\App\Http\Controllers\TableroDeliveryController::class, 'sincronizar']);
            Route::patch('tarjetas/{orden}', [\App\Http\Controllers\TableroDeliveryController::class, 'actualizarTarjeta'])->whereNumber('orden');
            Route::get('tarjetas/{orden}/productos', [\App\Http\Controllers\TableroDeliveryController::class, 'productos'])->whereNumber('orden');
            Route::get('tarjetas/{orden}/cobro', [\App\Http\Controllers\TableroDeliveryController::class, 'detalleCobro'])->whereNumber('orden');
            Route::post('tarjetas/{orden}/cobro', [PagoOrdenController::class, 'storeDelivery'])->whereNumber('orden');
            Route::post('tarjetas/{orden}/cobro-dividido', [PagoOrdenController::class, 'storeDeliveryDividido'])->whereNumber('orden');
        });
        Route::get('servicio/mesas', [MesaController::class, 'index']);
        Route::patch('servicio/fichas/{orden}/mesa', [ServicioController::class, 'actualizarMesa']);
        Route::patch('servicio/fichas/{orden}/destino', [ServicioController::class, 'actualizarDestino']);
        Route::get('servicio/productos', [ProductoController::class, 'index']);
        Route::post('servicio/reservas-stock/sincronizar', [ReservaStockController::class, 'sincronizar']);
        Route::delete('servicio/reservas-stock', [ReservaStockController::class, 'liberar']);
        Route::get('servicio/ordenes/buscar', [OrdenAdicionalController::class, 'buscar']);
        Route::get('servicio/autorizadores-cancelacion', [OrdenAdicionalController::class, 'autorizadoresCancelacion']);
        Route::get('servicio/ordenes/{orden}', [OrdenAdicionalController::class, 'show']);
        Route::post('servicio/ordenes/{orden}/adicionales', [OrdenAdicionalController::class, 'store']);
        Route::post('servicio/ordenes/{orden}/cancelar', [OrdenAdicionalController::class, 'cancelar'])->middleware('throttle:10,1');
        Route::post('servicio/preordenes/{orden}/activar', [OrdenController::class, 'activarPreorden']);
        Route::get('servicio/fichas', [ServicioController::class, 'index']);
        Route::post('servicio/sesion/actividad', [ServicioController::class, 'actividad']);
        Route::patch('servicio/sesion/disponibilidad', [ServicioController::class, 'actualizarDisponibilidad']);
        Route::post('servicio/sesion/cerrar', [ServicioController::class, 'cerrarSesion']);
        Route::post('servicio/fichas/{orden}/tomar', [ServicioController::class, 'tomar']);
        Route::post('servicio/fichas/{orden}/toque-cocina', [ServicioController::class, 'solicitarAtencionCocina']);
        Route::post('servicio/fichas/{orden}/apoyar', [ServicioController::class, 'apoyar']);
        Route::post('servicio/fichas/{orden}/liberar', [ServicioController::class, 'liberar']);
        Route::post('servicio/fichas/{orden}/ayuda', [ServicioController::class, 'resolverAyuda']);
        Route::post('servicio/detalles/{detalle}/colaborar', [ServicioController::class, 'colaborar']);
        Route::patch('servicio/detalles/{detalle}/confirmar', [ServicioController::class, 'confirmarDetalle']);
        Route::patch('servicio/detalles/{detalle}/desconfirmar', [ServicioController::class, 'desconfirmarDetalle']);
        Route::post('servicio/fichas/{orden}/entregar', [ServicioController::class, 'entregar']);
        Route::post('servicio/fichas/{orden}/entregar-categoria', [ServicioController::class, 'entregarCategoria']);
        Route::post('servicio/fichas/{orden}/entregar-completa', [ServicioController::class, 'entregarCompleta']);
        Route::post('servicio/fichas/{orden}/deshacer-entrega', [ServicioController::class, 'deshacerEntrega']);
        Route::patch('servicio/fichas/{orden}/cubiertos', [ServicioController::class, 'actualizarCubiertos']);
        Route::post('servicio/clientes/{cliente}/ubicacion', [ServicioController::class, 'actualizarUbicacionCliente']);
    });
});
