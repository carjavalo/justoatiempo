<?php

namespace App\Console\Commands;

use App\Models\Bitacora;
use App\Models\RolUsuario;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Crea a un administrador con acceso total, o le devuelve el acceso a quien perdió su contraseña, desde la terminal del
 * servidor (p. ej. la de cPanel), sin entrar a la plataforma. No pide ni recibe contraseñas (quedarían en el historial
 * de la terminal): da un código inicial, y con él la persona entra y crea la suya, como cuando se le da en Usuarios.
 */
class CrearAdministrador extends Command
{
    protected $signature = 'usuarios:administrador {correo? : Correo con el que va a entrar}';

    protected $description = 'Crea un administrador con acceso total o le da un código nuevo a uno que ya existe';

    public function handle(): int
    {
        $rol = RolUsuario::administrador();
        if (! $rol) {
            return $this->falla('No existe el rol Administrador en esta base de datos. Ejecuta antes: php artisan migrate');
        }

        $correo = mb_strtolower(trim((string) ($this->argument('correo') ?? $this->ask('Correo'))));
        if (! filter_var($correo, FILTER_VALIDATE_EMAIL) || mb_strlen($correo) > 150) {
            return $this->falla('Escribe un correo válido, por ejemplo: php artisan usuarios:administrador nombre@empresa.com');
        }

        $datos = ['email' => $correo, 'rol_id' => $rol->id, 'activo' => true, 'acceso' => true];

        $persona = User::where('email', $correo)->first();
        if (! $persona) {
            $cedula = preg_replace('/[\s.,-]/', '', (string) $this->ask('Cédula (solo números)'));
            if (! preg_match('/^\d{5,12}$/', $cedula)) {
                return $this->falla('La cédula va solo con números, entre 5 y 12.');
            }

            // Una persona, un registro: si la cédula ya está (vigente o eliminada), es esa misma persona
            $persona = User::where('cedula', $cedula)->first()
                ?? User::onlyTrashed()->where('cedula', $cedula)->latest('deleted_at')->first();
            if ($persona && ! $persona->trashed() && $persona->email) {
                return $this->falla("Esa cédula es de {$persona->name}, que entra con {$persona->email}. Ejecuta el comando con ese correo.");
            }
        }

        if ($persona) {
            $estado = match (true) {
                $persona->trashed() => 'está eliminada y volverá con su historial',
                ! $persona->activo => 'está desactivada',
                default => "su rol es {$persona->nombreRol()}",
            };
            $this->line("Ya está registrada: {$persona->name} ({$estado}).");
            if (! $this->confirma('¿Dejarla como administradora, con un código nuevo? Su contraseña actual dejará de servir')) {
                return $this->cancelado();
            }
        } else {
            foreach (['nombres' => 'Nombres', 'primer_apellido' => 'Primer apellido'] as $campo => $pregunta) {
                $datos[$campo] = trim((string) $this->ask($pregunta));
                if ($datos[$campo] === '' || mb_strlen($datos[$campo]) > 80) {
                    return $this->falla("{$pregunta}: es obligatorio, de máximo 80 letras.");
                }
            }
            $datos += ['cedula' => $cedula, 'cargo' => 'Administrador'];
            if (! $this->confirma("¿Crear a {$datos['nombres']} {$datos['primer_apellido']} como administrador, con acceso total?")) {
                return $this->cancelado();
            }
        }

        $persona = DB::transaction(function () use ($persona, $datos) {
            $datos += User::contrasenaInicial();
            $antes = $persona?->nombreRol();
            match (true) {
                $persona === null => $persona = User::create($datos),
                $persona->trashed() => $persona->reincorporar($datos, ['por_consola' => true]),
                default => $persona->update($datos),
            };
            // Se lo da quien administra el servidor: el correo queda verificado
            $persona->markEmailAsVerified();
            // Las sesiones abiertas con la contraseña anterior dejan de valer
            DB::table(config('session.table', 'sessions'))->where('user_id', $persona->id)->delete();
            Bitacora::registrar('administrador_por_consola', $persona, ['nombre' => $persona->name, 'rol_antes' => $antes]);

            return $persona;
        });

        $this->newLine();
        $this->info("Listo: {$persona->name} es administrador, con acceso total.");
        $this->line("  Entra en:       {$this->direccion()}");
        $this->line("  Correo:         {$persona->email}");
        $this->line('  Código inicial: '.User::formatoCodigo($persona->codigo_inicial));
        $this->newLine();
        $this->line('El código va en el campo de la contraseña. Al entrar, la plataforma le pide crear la suya.');

        return self::SUCCESS;
    }

    private function direccion(): string
    {
        return route('login');
    }

    /** El confirm() de Laravel solo entiende "yes": aquí se responde en español. Sin respuesta, no. */
    private function confirma(string $pregunta): bool
    {
        return (bool) preg_match('/^\s*s/iu', (string) $this->ask("{$pregunta} (sí/no)", 'no'));
    }

    private function cancelado(): int
    {
        $this->line('Cancelado: no se cambió nada.');

        return self::FAILURE;
    }

    private function falla(string $mensaje): int
    {
        $this->error($mensaje);

        return self::FAILURE;
    }
}
