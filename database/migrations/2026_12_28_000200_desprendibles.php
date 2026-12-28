<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Desprendibles de pago por quincena: lo que las tarifas de pago suman y descuentan, cómo se le paga a cada persona y
 * sus averías, préstamos, descuentos y saldos.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Solo en el pago
        Schema::table('tarifas', function (Blueprint $t) {
            $t->boolean('turno_proporcional')->default(false)->after('recargo_madrugada');
            $t->decimal('auxilio_mes', 14, 4)->default(0)->after('turno_proporcional');
            $t->decimal('salud_pension', 5, 2)->default(0)->after('auxilio_mes');
        });

        // Rige desde su quincena hasta que empieza otra de la misma persona: lo ya pagado conserva la suya
        Schema::create('nomina_formas_pago', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $t->date('desde');
            // Sin valores, el turno es el de la tarifa de pago
            $t->decimal('turno', 14, 4)->nullable();
            $t->decimal('turno_dominical', 14, 4)->nullable();
            $t->boolean('auxilio')->default(true);
            $t->boolean('salud_pension')->default(true);
            $t->foreignId('registrada_por')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();

            $t->unique(['user_id', 'desde']);
        });

        // Una avería o un préstamo: se paga con abonos de cada quincena
        Schema::create('nomina_deudas', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $t->date('desde');
            $t->string('concepto', 120);
            $t->decimal('valor', 14, 2);
            $t->foreignId('registrada_por')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->softDeletes();

            $t->index(['user_id', 'desde']);
        });

        Schema::create('nomina_movimientos', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $t->date('quincena');
            $t->enum('tipo', ['abono', 'descuento', 'pago']);
            $t->string('concepto', 120)->nullable();
            $t->decimal('valor', 14, 2);
            $t->foreignId('deuda_id')->nullable()->constrained('nomina_deudas')->restrictOnDelete();
            $t->foreignId('registrado_por')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();

            $t->index(['user_id', 'quincena']);
            $t->unique(['deuda_id', 'quincena']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('nomina_movimientos');
        Schema::dropIfExists('nomina_deudas');
        Schema::dropIfExists('nomina_formas_pago');
        Schema::table('tarifas', fn (Blueprint $t) => $t->dropColumn(['turno_proporcional', 'auxilio_mes', 'salud_pension']));
    }
};
