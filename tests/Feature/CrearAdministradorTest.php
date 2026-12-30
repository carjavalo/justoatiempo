<?php

namespace Tests\Feature;

use App\Models\Bitacora;
use App\Models\RolUsuario;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** php artisan usuarios:administrador: crear un administrador, o devolverle el acceso, desde la terminal del servidor. */
class CrearAdministradorTest extends TestCase
{
    use RefreshDatabase;

    private const CONFIRMAR_CREAR = '¿Crear a Marta Ríos como administrador, con acceso total? (sí/no)';

    private const CONFIRMAR_EXISTENTE = '¿Dejarla como administradora, con un código nuevo? Su contraseña actual dejará de servir (sí/no)';

    public function test_crea_un_administrador_que_entra_con_su_codigo_y_crea_su_contrasena(): void
    {
        $this->artisan('usuarios:administrador', ['correo' => 'Marta@Empresa.com'])
            ->expectsQuestion('Cédula (solo números)', '1.144.123.456')
            ->expectsQuestion('Nombres', 'Marta')
            ->expectsQuestion('Primer apellido', 'Ríos')
            ->expectsQuestion(self::CONFIRMAR_CREAR, 'sí')
            ->assertSuccessful();

        $marta = User::where('email', 'marta@empresa.com')->sole();
        $this->assertSame(['Marta Ríos', '1144123456', RolUsuario::administrador()->id, true, true, true], [$marta->name, $marta->cedula, $marta->rol_id, $marta->activo, $marta->acceso, $marta->debe_cambiar_contrasena]);
        $this->assertTrue($marta->esAdmin() && $marta->rolUsuario->esTotal());
        $this->assertNotNull($marta->email_verified_at);
        $this->assertSame(1, Bitacora::where('accion', 'administrador_por_consola')->where('modelo_id', $marta->id)->count());

        $this->post('/login', ['email' => 'marta@empresa.com', 'password' => User::formatoCodigo($marta->codigo_inicial)]);
        $this->assertAuthenticatedAs($marta);
        $this->get('/usuarios')->assertRedirect(route('password.edit'));
    }

    public function test_a_quien_olvido_su_contrasena_le_da_un_codigo_y_cierra_sus_sesiones(): void
    {
        $admin = User::factory()->admin()->create(['email' => 'jefe@empresa.com', 'password' => 'la-que-olvido-1']);
        DB::table('sessions')->insert(['id' => 'abierta', 'user_id' => $admin->id, 'payload' => '', 'last_activity' => time()]);
        $personas = User::count();

        $this->assertSame(0, $this->responder('jefe@empresa.com', [self::CONFIRMAR_EXISTENTE => 'si']));

        $admin->refresh();
        $this->assertSame($personas, User::count());
        $this->assertDatabaseMissing('sessions', ['id' => 'abierta']);
        $this->post('/login', ['email' => 'jefe@empresa.com', 'password' => 'la-que-olvido-1']);
        $this->assertGuest();
        $this->post('/login', ['email' => 'jefe@empresa.com', 'password' => $admin->codigo_inicial]);
        $this->assertAuthenticatedAs($admin);
    }

    public function test_activa_y_da_el_rol_a_quien_estaba_desactivado(): void
    {
        $persona = User::factory()->create(['email' => 'ana@empresa.com', 'activo' => false]);

        $this->assertSame(0, $this->responder('ana@empresa.com', [self::CONFIRMAR_EXISTENTE => 'sí']));

        $persona->refresh();
        $this->assertTrue($persona->activo && $persona->acceso && $persona->esAdmin());
    }

    public function test_la_cedula_ya_registrada_no_crea_otra_persona(): void
    {
        $sinCorreo = User::factory()->create(['cedula' => '1100000', 'email' => null, 'acceso' => false]);
        $eliminada = User::factory()->create(['cedula' => '1200000', 'email' => null]);
        $eliminada->delete();
        User::factory()->create(['cedula' => '1300000', 'email' => 'otro@empresa.com']);
        $personas = User::withTrashed()->count();

        $this->assertSame(0, $this->responder('uno@empresa.com', ['Cédula (solo números)' => '1100000', self::CONFIRMAR_EXISTENTE => 'sí']));
        $this->assertSame(0, $this->responder('dos@empresa.com', ['Cédula (solo números)' => '1200000', self::CONFIRMAR_EXISTENTE => 'sí']));
        // Ya entra con otro correo: no se le cambia sin que nadie lo note
        $this->assertSame(1, $this->responder('tres@empresa.com', ['Cédula (solo números)' => '1300000']));

        $this->assertSame($personas, User::withTrashed()->count());
        $this->assertSame('uno@empresa.com', $sinCorreo->refresh()->email);
        $this->assertTrue($sinCorreo->esAdmin() && $sinCorreo->puedeIngresar());
        $vuelve = User::find($eliminada->id);
        $this->assertTrue($vuelve !== null && $vuelve->esAdmin() && $vuelve->puedeIngresar());
        $this->assertDatabaseMissing('users', ['email' => 'tres@empresa.com']);
    }

    public function test_sin_confirmar_o_con_datos_invalidos_no_cambia_nada(): void
    {
        $persona = User::factory()->create(['email' => 'ana@empresa.com']);
        $antes = $persona->refresh()->getAttributes();

        $this->assertSame(1, $this->responder('ana@empresa.com', [self::CONFIRMAR_EXISTENTE => 'no']));
        $this->assertSame(1, $this->responder('no-es-un-correo', []));
        $this->assertSame(1, $this->responder('nueva@empresa.com', ['Cédula (solo números)' => '12ab']));
        // Sin nadie que responda (p. ej. en una tarea programada) tampoco
        $this->assertSame(1, Artisan::call('usuarios:administrador', ['correo' => 'ana@empresa.com', '--no-interaction' => true]));

        $this->assertSame($antes, $persona->refresh()->getAttributes());
        $this->assertSame(1, User::count());
    }

    /** @param  array<string, string>  $respuestas */
    private function responder(string $correo, array $respuestas): int
    {
        $comando = $this->artisan('usuarios:administrador', ['correo' => $correo]);
        foreach ($respuestas as $pregunta => $respuesta) {
            $comando->expectsQuestion($pregunta, $respuesta);
        }

        return $comando->run();
    }
}
