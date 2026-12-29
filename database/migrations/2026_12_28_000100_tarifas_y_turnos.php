<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Liquidación: las tarifas (lo que se cobra al cliente y lo que se paga a la persona) y los turnos trabajados.
 *
 * Una tarifa rige desde su fecha hasta que empieza otra del mismo lugar: cambiarla es crear una nueva, para que lo ya
 * trabajado conserve la suya. Sin empresa, sede, sucursal ni ciudad es la general.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tarifas', function (Blueprint $t) {
            $t->id();
            $t->enum('tipo', ['cobro', 'pago']);
            $t->string('nombre', 120);
            $t->foreignId('empresa_id')->nullable()->constrained('empresas')->restrictOnDelete();
            $t->foreignId('sede_id')->nullable()->constrained('sedes')->restrictOnDelete();
            $t->foreignId('sucursal_id')->nullable()->constrained('sucursales')->restrictOnDelete();
            $t->string('ciudad', 80)->nullable();
            $t->date('desde');

            // Valor del turno completo y de cada hora extra o recargo (cuatro decimales: así vienen los del cuadro)
            $t->decimal('turno', 14, 4);
            $t->decimal('turno_dominical', 14, 4);
            $t->decimal('extra_diurna', 14, 4);
            $t->decimal('extra_nocturna', 14, 4);
            $t->decimal('recargo_nocturno', 14, 4);
            $t->decimal('extra_dominical_diurna', 14, 4);
            $t->decimal('extra_dominical_nocturna', 14, 4);
            $t->decimal('recargo_nocturno_dominical', 14, 4);

            // Reglas del cálculo
            $t->unsignedSmallInteger('minutos_turno')->default(420);
            $t->time('noche_desde')->default('19:00');
            $t->time('noche_hasta')->default('06:00');
            $t->boolean('recargo_en_extra')->default(true);
            $t->boolean('recargo_madrugada')->default(false);

            // Solo en el cobro: porcentajes sobre el total de los servicios (el IVA, sobre la utilidad)
            $t->decimal('administracion', 5, 2)->default(0);
            $t->decimal('imprevistos', 5, 2)->default(0);
            $t->decimal('utilidad', 5, 2)->default(0);
            $t->decimal('iva_utilidad', 5, 2)->default(0);

            $t->foreignId('creada_por')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->softDeletes();

            $t->index(['tipo', 'desde']);
        });

        Schema::create('turnos_trabajados', function (Blueprint $t) {
            $t->id();
            $t->date('fecha');
            $t->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $t->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $t->foreignId('sede_id')->nullable()->constrained('sedes')->restrictOnDelete();
            $t->foreignId('sucursal_id')->nullable()->constrained('sucursales')->restrictOnDelete();
            // Sin vehículo, trabajó en bodega
            $t->foreignId('vehiculo_id')->nullable()->constrained('vehiculos')->restrictOnDelete();
            $t->string('analista', 120)->nullable();
            // Si la hora de fin es menor que la de inicio, terminó al día siguiente
            $t->time('hora_inicio');
            $t->time('hora_fin');
            $t->foreignId('registrado_por')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->softDeletes();

            $t->index(['empresa_id', 'fecha']);
            $t->index(['user_id', 'fecha']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('turnos_trabajados');
        Schema::dropIfExists('tarifas');
    }
};
