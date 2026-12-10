<?php

use App\Http\Controllers\AboutController;
use App\Http\Controllers\AccountController;
use App\Http\Controllers\AdminStatsController;
use App\Http\Controllers\AdminUserController;
use App\Http\Controllers\BudgetController;
use App\Http\Controllers\CategoryController;
use App\Http\Controllers\ChartsController;
use App\Http\Controllers\CotizacionController;
use App\Http\Controllers\CuentaPendienteController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DollarSettingsController;
use App\Http\Controllers\ExportController;
use App\Http\Controllers\HerramientasController;
use App\Http\Controllers\ImportacionController;
use App\Http\Controllers\Legales\LegalesController;
use App\Http\Controllers\MonthlyPdfController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\PreferencesController;
use App\Http\Controllers\RecurringTransactionController;
use App\Http\Controllers\ReminderController;
use App\Http\Controllers\ReportsController;
use App\Http\Controllers\SyncController;
use App\Http\Controllers\SupercategoryController;
use App\Http\Controllers\TransactionController;
use App\Http\Controllers\ProfileController;
use App\Models\Currency;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

Route::get('/', function () {
    return Auth::check()
        ? redirect()->route('dashboard')
        : redirect()->route('login');
});

// Textos legales: públicos (los pide el registro y Google) y, con sesión,
// exentos del middleware AceptoTerminos.
Route::get('/terminos', [LegalesController::class, 'terminos'])->name('terminos');
Route::get('/privacidad', [LegalesController::class, 'privacidad'])->name('privacidad');
Route::inertia('/cookies', 'Cookies')->name('cookies');

Route::middleware('auth')->group(function () {
    Route::get('/terminos/aceptar', [LegalesController::class, 'aceptar'])->name('terminos.aceptar');
    Route::post('/terminos/aceptar', [LegalesController::class, 'guardarAceptacion'])->name('terminos.aceptar.store');
    Route::get('/exportacion/datos', ExportController::class)->name('exportacion.datos');
    // La espera de una cuenta que ningún admin autorizó (middleware CuentaAprobada).
    Route::get('/cuenta/pendiente', CuentaPendienteController::class)->name('cuenta.pendiente');
});

Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard');

    Route::get('/charts', [ChartsController::class, 'index'])->name('charts.index');
    Route::get('/reports', [ReportsController::class, 'index'])->name('reports.index');
    Route::get('/informes/pdf', MonthlyPdfController::class)->name('reports.pdf');

    // Presupuestos
    Route::get('/budgets', [BudgetController::class, 'index'])->name('budgets.index');
    Route::post('/budgets', [BudgetController::class, 'store'])->name('budgets.store');
    Route::delete('/budgets/{budget}', [BudgetController::class, 'destroy'])->name('budgets.destroy');

    Route::get('/supercategories', [SupercategoryController::class, 'index'])->name('supercategories.index');
    Route::post('/supercategories', [SupercategoryController::class, 'store'])->name('supercategories.store');
    Route::patch('/supercategories/{supercategory}', [SupercategoryController::class, 'update'])->name('supercategories.update');
    Route::delete('/supercategories/{supercategory}', [SupercategoryController::class, 'destroy'])->name('supercategories.destroy');

    // Transacciones recurrentes
    Route::get('/recurring', [RecurringTransactionController::class, 'index'])->name('recurring.index');
    Route::post('/recurring', [RecurringTransactionController::class, 'store'])->name('recurring.store');
    Route::patch('/recurring/{recurring}', [RecurringTransactionController::class, 'update'])->name('recurring.update');
    Route::delete('/recurring/{recurring}', [RecurringTransactionController::class, 'destroy'])->name('recurring.destroy');

    // Recordatorios
    Route::get('/reminders', [ReminderController::class, 'index'])->name('reminders.index');
    Route::post('/reminders', [ReminderController::class, 'store'])->name('reminders.store');
    Route::patch('/reminders/{reminder}', [ReminderController::class, 'update'])->name('reminders.update');
    Route::delete('/reminders/{reminder}', [ReminderController::class, 'destroy'])->name('reminders.destroy');
    Route::get('/settings', fn () => Inertia::render('Settings/Index', [
        'currencies' => Currency::orderBy('code')->get(['code', 'name', 'symbol']),
    ]))->name('settings.index');

    Route::get('/about', AboutController::class)->name('about');

    // Herramientas: calculadoras portadas de CalculAR.
    Route::get('/herramientas/descuento-con-tope', [HerramientasController::class, 'descuento'])->name('herramientas.descuento');
    Route::get('/herramientas/rendimiento-cuenta', [HerramientasController::class, 'rendimiento'])->name('herramientas.rendimiento');

    Route::patch('/preferences', [PreferencesController::class, 'update'])->name('preferences.update');

    // Ajustes → Cotización del dólar (el dólar por defecto de cada usuario).
    Route::get('/settings/dollar', [DollarSettingsController::class, 'index'])->name('settings.dollar');
    Route::patch('/settings/dollar', [DollarSettingsController::class, 'updatePreferences'])->name('settings.dollar.update');

    // Cambios hechos sin conexión (la cola de la app, ver resources/js/offline)
    Route::post('/sync', SyncController::class)->name('sync');

    // Notificaciones (campanita)
    Route::post('/notifications/read', [NotificationController::class, 'markRead'])->name('notifications.read');
    Route::delete('/notifications/{alert}', [NotificationController::class, 'destroy'])->name('notifications.destroy');

    // Transacciones
    Route::get('/transactions/create', [TransactionController::class, 'create'])->name('transactions.create');
    Route::get('/transactions/search', [TransactionController::class, 'search'])->name('transactions.search');
    Route::get('/transactions/{transaction}/edit', [TransactionController::class, 'edit'])->name('transactions.edit');
    Route::post('/transactions', [TransactionController::class, 'store'])->name('transactions.store');
    Route::post('/transactions/{transaction}', [TransactionController::class, 'update'])->name('transactions.update');
    Route::patch('/transactions/{transaction}/paid', [TransactionController::class, 'paid'])->name('transactions.paid');
    Route::delete('/transactions/{transaction}', [TransactionController::class, 'destroy'])->name('transactions.destroy');
    // Cotización del dólar para precargar un movimiento en USD (API de bambudev).
    Route::get('/cotizacion', CotizacionController::class)->name('cotizacion');

    // Importar movimientos desde el reporte de Mercado Pago.
    Route::get('/importar', [ImportacionController::class, 'index'])->name('importar.index');
    Route::post('/importar', [ImportacionController::class, 'leer'])->name('importar.leer');
    Route::get('/importar/revisar', [ImportacionController::class, 'revisar'])->name('importar.revisar');
    Route::post('/importar/confirmar', [ImportacionController::class, 'confirmar'])->name('importar.confirmar');
    Route::delete('/importar', [ImportacionController::class, 'cancelar'])->name('importar.cancelar');

    // Cuentas
    Route::get('/accounts', [AccountController::class, 'index'])->name('accounts.index');
    Route::post('/accounts', [AccountController::class, 'store'])->name('accounts.store');
    Route::patch('/accounts/{account}', [AccountController::class, 'update'])->name('accounts.update');
    Route::delete('/accounts/{account}', [AccountController::class, 'destroy'])->name('accounts.destroy');

    // Categorías
    Route::get('/categories', [CategoryController::class, 'index'])->name('categories.index');
    Route::post('/categories', [CategoryController::class, 'store'])->name('categories.store');
    Route::post('/categories/{category}', [CategoryController::class, 'update'])->name('categories.update');
    Route::delete('/categories/{category}', [CategoryController::class, 'destroy'])->name('categories.destroy');

    // Administración (solo admin)
    Route::middleware('admin')->group(function () {
        Route::get('/admin/users', [AdminUserController::class, 'index'])->name('admin.users.index');
        // Estadísticas de uso: solo totales anónimos (ver el controller).
        Route::get('/admin/stats', AdminStatsController::class)->name('admin.stats');
        Route::patch('/admin/users/{user}/role', [AdminUserController::class, 'updateRole'])->name('admin.users.role');
        Route::post('/admin/users/{user}/approve', [AdminUserController::class, 'approve'])->name('admin.users.approve');
        Route::post('/admin/users/{user}/revoke', [AdminUserController::class, 'revoke'])->name('admin.users.revoke');
        Route::delete('/admin/users/{user}', [AdminUserController::class, 'reject'])->name('admin.users.reject');
        // La API de cotización del dólar es una sola para toda la app.
        Route::put('/settings/dollar/api', [DollarSettingsController::class, 'updateApi'])->name('settings.dollar.api');
    });
});

Route::middleware('auth')->group(function () {
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');
});

require __DIR__.'/auth.php';
