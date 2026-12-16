<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Las acciones de desempeño (felicitaciones, llamados de atención…) guardan dónde se registraron. Quien trabaja en
 * dos empresas no debe ver en una los llamados de atención de la otra. Las que ya existen toman el lugar de su informe
 * o de su novedad; las que no tienen ninguno quedan sin lugar.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('acciones_desempeno', function (Blueprint $t) {
            $t->foreignId('empresa_id')->nullable()->after('novedad_id')->constrained('empresas')->nullOnDelete();
            $t->foreignId('sede_id')->nullable()->after('empresa_id')->constrained('sedes')->nullOnDelete();
            $t->foreignId('sucursal_id')->nullable()->after('sede_id')->constrained('sucursales')->nullOnDelete();
        });

        // Del informe del día: su sede y sucursal (la empresa, la de la sede)
        DB::statement(<<<'SQL'
            update acciones_desempeno a
            join informes_diarios i on i.id = a.informe_id
            left join sedes s on s.id = i.sede_id
            set a.empresa_id = s.empresa_id, a.sede_id = i.sede_id, a.sucursal_id = i.sucursal_id
            where a.sede_id is null
            SQL);

        // De la novedad que la originó
        DB::statement(<<<'SQL'
            update acciones_desempeno a
            join novedades_linea n on n.id = a.novedad_id
            set a.empresa_id = n.empresa_id, a.sede_id = n.sede_id, a.sucursal_id = n.sucursal_id
            where a.sede_id is null and a.empresa_id is null
            SQL);
    }

    public function down(): void
    {
        Schema::table('acciones_desempeno', function (Blueprint $t) {
            $t->dropConstrainedForeignId('sucursal_id');
            $t->dropConstrainedForeignId('sede_id');
            $t->dropConstrainedForeignId('empresa_id');
        });
    }
};
