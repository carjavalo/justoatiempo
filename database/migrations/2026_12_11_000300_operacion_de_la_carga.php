<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cada carga de Drivin es de una operación: la empresa, la sede y la sucursal que se eligen al subir el archivo (vacío:
 * todas, solo para quien ve todas las empresas). Solo se importan sus filas y solo se muestra su personal.
 *
 * El mismo archivo ya no es único por sí solo: cada operación puede cargar el mismo export de Drivin. La columna
 * calculada `operacion` ("empresa-sede-sucursal", 0 si falta) entra en el índice único con el archivo; que dos cargas
 * del mismo archivo no se crucen (p. ej. "todas" y una empresa) lo cuida la aplicación.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cargas', function (Blueprint $t) {
            // Sin borrado en cascada ni "set null": MySQL no lo permite en columnas de las que depende una calculada
            $t->foreignId('empresa_id')->nullable()->after('fecha_operacion')->constrained('empresas')->restrictOnDelete();
            $t->foreignId('sede_id')->nullable()->after('empresa_id')->constrained('sedes')->restrictOnDelete();
            $t->foreignId('sucursal_id')->nullable()->after('sede_id')->constrained('sucursales')->restrictOnDelete();
        });

        Schema::table('cargas', function (Blueprint $t) {
            $t->string('operacion', 40)->storedAs("concat(ifnull(`empresa_id`, 0), '-', ifnull(`sede_id`, 0), '-', ifnull(`sucursal_id`, 0))")->after('sucursal_id');
        });

        // Primero el índice nuevo y después el viejo
        Schema::table('cargas', fn (Blueprint $t) => $t->unique(['archivo_hash', 'operacion', 'vigente'], 'cargas_vigente_operacion'));
        Schema::table('cargas', fn (Blueprint $t) => $t->dropUnique('cargas_vigente_1'));
    }

    public function down(): void
    {
        Schema::table('cargas', fn (Blueprint $t) => $t->unique(['archivo_hash', 'vigente'], 'cargas_vigente_1'));
        Schema::table('cargas', fn (Blueprint $t) => $t->dropUnique('cargas_vigente_operacion'));
        Schema::table('cargas', fn (Blueprint $t) => $t->dropColumn('operacion'));
        Schema::table('cargas', function (Blueprint $t) {
            $t->dropConstrainedForeignId('sucursal_id');
            $t->dropConstrainedForeignId('sede_id');
            $t->dropConstrainedForeignId('empresa_id');
        });
    }
};
