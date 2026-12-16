<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Una persona puede trabajar en varias empresas y sedes con una función distinta en cada una: cada asignación guarda
 * su cargo (vacío: el de la persona) y si en ese lugar gestiona según su rol o solo trabaja ahí. Así, quien coordina
 * en Ditransa y es auxiliar en otra empresa no gestiona la otra empresa. Solo agrega columnas: lo existente sigue igual
 * (todas las asignaciones actuales gestionan, como hasta hoy).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('asignaciones', function (Blueprint $t) {
            $t->string('cargo', 120)->nullable()->after('sucursal_id');
            $t->boolean('gestiona')->default(true)->after('cargo');
        });
    }

    public function down(): void
    {
        Schema::table('asignaciones', fn (Blueprint $t) => $t->dropColumn(['cargo', 'gestiona']));
    }
};
