<?php

namespace App\Http\Requests\Admin;

use App\Models\RolUsuario;
use App\Models\User;
use App\Support\Permisos;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\Validator;

/**
 * Crear o editar a una persona del personal: sus datos, su rol, su cargo, su foto y su ARL, y si entra a la plataforma
 * (con correo y contraseña) o no (auxiliares y operarios que solo necesitan su carnet). Dónde presta el servicio
 * (empresas, sedes, sucursales y líneas) va aparte, en Asignaciones.
 */
class UsuarioRequest extends FormRequest
{
    use LimpiaTexto;

    /** Los avisos de una cédula o un correo que ya son de otra persona (también los usa UsuarioController). */
    public const CEDULA_REPETIDA = 'Ya hay un usuario con esta cédula.';

    public const CORREO_REPETIDO = 'Ya hay un usuario con este correo.';

    /** Crear o editar, según el permiso de su rol (la ruta ya lo pide; aquí se confirma). */
    public function authorize(): bool
    {
        $usuario = $this->route('usuario');

        // Nadie edita a alguien con más acceso que el suyo (podría tomar su cuenta cambiándole la contraseña)
        return (bool) $this->user()?->puede($usuario ? 'usuarios.editar' : 'usuarios.crear')
            && (! $usuario || $this->user()->cubreA($usuario));
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'nombres' => $this->texto('nombres'),
            'primer_apellido' => $this->texto('primer_apellido'),
            'segundo_apellido' => $this->texto('segundo_apellido') ?: null,
            // La cédula se guarda solo con sus números ("1.144.123.456" → "1144123456")
            'cedula' => is_string($c = $this->input('cedula')) ? (preg_replace('/[\s.,-]/', '', $c) ?: null) : $c,
            'cargo' => $this->texto('cargo') ?: null,
            // "o +" o "o positivo" llegan como "O+"
            'rh' => is_string($rh = $this->input('rh')) ? (strtr(mb_strtoupper(preg_replace('/\s+/', '', $rh)), ['POSITIVO' => '+', 'NEGATIVO' => '-']) ?: null) : $rh,
            'eps' => $this->texto('eps') ?: null,
            'arl_entidad' => $this->texto('arl_entidad') ?: null,
            'email' => is_string($e = $this->texto('email')) ? (mb_strtolower($e) ?: null) : $e,
            'password' => $this->input('password') ?: null,
            // Sin decirlo, como siempre: entra a la plataforma
            'acceso' => $this->has('acceso') ? $this->input('acceso') : true,
            'restablecer' => $this->boolean('restablecer'),
            'telefono' => $this->texto('telefono') ?: null,
            'ciudad' => $this->texto('ciudad') ?: null,
            'fecha_nacimiento' => $this->input('fecha_nacimiento') ?: null,
            'fecha_ingreso' => $this->input('fecha_ingreso') ?: null,
        ]);
    }

    public function rules(): array
    {
        /** @var User|null $usuario */
        $usuario = $this->route('usuario');

        return [
            'nombres' => ['required', 'string', 'max:80'],
            'primer_apellido' => ['required', 'string', 'max:80'],
            'segundo_apellido' => ['nullable', 'string', 'max:80'],
            // Una persona, un registro: al crearla la cédula es obligatoria, tenga o no acceso (con ella se reconoce si ya
            // estaba registrada). Al editar, quien se registró antes sin cédula sigue editándose sin ella, salvo sin acceso:
            // entonces es la que la identifica (en su carnet y en las entregas de Drivin). Que no se repita se revisa en
            // after(): si ya es de alguien, el aviso dice qué hacer (asignarla a la propia operación); si es de alguien
            // eliminado, esa persona vuelve
            'cedula' => ['nullable', Rule::requiredIf(fn () => ! $this->route('usuario')), 'required_unless:acceso,true', 'string', 'regex:/^\d{5,12}$/'],
            // Sin rol y cargo no se crea el usuario: el cargo va en su carnet
            'cargo' => ['required', 'string', 'max:60'],
            // Van en el carnet, donde antes iba el correo
            'rh' => ['nullable', Rule::in(User::RH)],
            'eps' => ['nullable', 'string', 'max:80'],
            'arl_entidad' => ['nullable', 'string', 'max:80'],
            'acceso' => ['required', 'boolean'],
            // Ingresa con su correo o con su cédula: con acceso, al menos uno de los dos (al crearla ya se pide la cédula,
            // así que el correo solo falta al editar a alguien registrado sin cédula)
            'email' => ['nullable', Rule::requiredIf(fn () => $usuario && $this->boolean('acceso') && blank($this->input('cedula'))), 'string', 'email', 'max:150', Rule::unique('users', 'email')->whereNull('deleted_at')->ignore($usuario?->id)],
            'rol_id' => ['required', 'integer', Rule::exists('roles', 'id')],
            // Con acceso y sin contraseña aún: la que se escriba o, en blanco, un código inicial (con él entra y crea la
            // suya). Al editar, en blanco conserva la actual. Sin acceso no se usa.
            'password' => ['nullable', 'string', 'max:255', Password::defaults()],
            // Darle un código inicial nuevo, p. ej. si olvidó su contraseña y no tiene correo para restablecerla
            'restablecer' => ['boolean'],
            'telefono' => ['nullable', 'string', 'max:30', 'regex:/^[0-9+()\s-]{7,30}$/'],
            'ciudad' => ['nullable', 'string', 'max:80'],
            'fecha_nacimiento' => ['nullable', 'date', 'before:-14 years'],
            'fecha_ingreso' => ['nullable', 'date', 'before_or_equal:+1 month'],
            // Foto para el carnet: opcional (el navegador ya la reduce; el tope cubre fotos sin reducir)
            'foto' => ['nullable', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:8192'],
            'quitar_foto' => ['nullable', 'boolean'],
            // Certificado de ARL: imagen (las fotos se reducen en el navegador) o PDF
            'arl' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:10240'],
            'quitar_arl' => ['nullable', 'boolean'],
        ];
    }

    public function after(): array
    {
        return [fn (Validator $validator) => $this->cedulaRegistrada($validator), function (Validator $validator) {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            /** @var User|null $usuario */
            $usuario = $this->route('usuario');
            $rol = RolUsuario::find($this->integer('rol_id'));
            $miRol = $this->user()->rolUsuario;

            // Si también trabaja donde quien edita no gestiona, lo que vale en todas partes no lo cambia él
            if ($usuario && $usuario->trabajaDondeNoGestiona($this->user())) {
                $this->soloLoDeSuOperacion($validator, $usuario);

                return;
            }

            if (! $rol->activo && $rol->id !== $usuario?->rol_id) {
                $validator->errors()->add('rol_id', 'Este rol está inactivo: actívalo en Roles antes de asignarlo.');
            }

            // Solo se asignan roles con, como mucho, los permisos del propio (nadie da más acceso del que tiene)
            if ($rol->id !== $usuario?->rol_id && ! $miRol?->cubre($rol)) {
                $validator->errors()->add('rol_id', 'Este rol tiene permisos que el tuyo no tiene: no puedes asignarlo.');
            }

            // Siempre queda al menos una persona activa, con acceso, con el rol Administrador (la que puede corregir todo)
            $administrador = RolUsuario::administrador();
            $otroAdministrador = fn () => User::where('rol_id', $administrador->id)->where('activo', true)->where('acceso', true)->whereKeyNot($usuario->id)->exists();
            if ($usuario && $administrador && $usuario->rol_id === $administrador->id && $rol->id !== $administrador->id && ! $otroAdministrador()) {
                $validator->errors()->add('rol_id', "Es la única persona con el rol {$administrador->nombre} que puede entrar a la plataforma: dáselo antes a otra persona.");
            }

            // Nadie se quita a sí mismo la entrada a la plataforma
            if ($usuario?->is($this->user()) && ! $this->boolean('acceso')) {
                $validator->errors()->add('acceso', 'No puedes quitarte tu propio acceso: pídeselo a otra persona.');
            }

            if ($usuario && $administrador && $usuario->rol_id === $administrador->id && $usuario->acceso && ! $this->boolean('acceso') && ! $otroAdministrador()) {
                $validator->errors()->add('acceso', "Es la única persona con el rol {$administrador->nombre} que puede entrar a la plataforma: dale acceso antes a otra.");
            }

            // Nadie se quita a sí mismo lo que necesita para corregir usuarios y roles
            if ($usuario?->is($this->user())) {
                $quitados = array_diff(array_intersect(Permisos::IMPRESCINDIBLES, $miRol?->permisos ?? []), $rol->permisos ?? []);
                if ($quitados !== []) {
                    $validator->errors()->add('rol_id', 'No puedes cambiarte a un rol sin los permisos para editar usuarios y roles. Pídeselo a otra persona.');
                }
            }

        }];
    }

    /**
     * Una persona, un registro: la cédula no se repite entre los registros vigentes. Si ya es de alguien que quien
     * registra no ve (trabaja en otra operación) y puede sumarla a la suya, el aviso lo dice y la pantalla ofrece
     * asignarla (`cedula_registrada`), sin decir quién es ni dónde trabaja. La de alguien eliminado no cuenta: al
     * registrarla vuelve esa misma persona (ver eliminada()).
     */
    private function cedulaRegistrada(Validator $validator): void
    {
        /** @var User|null $usuario */
        $usuario = $this->route('usuario');
        $cedula = $this->input('cedula');
        if (! is_string($cedula) || $cedula === '' || $validator->errors()->has('cedula')) {
            return;
        }

        $duena = User::where('cedula', $cedula)->when($usuario, fn ($q) => $q->whereKeyNot($usuario->id))->first();
        if (! $duena) {
            // Al registrar la cédula de alguien eliminado vuelve esa persona: con otro apellido, la cédula probablemente
            // está mal escrita y se uniría a la historia de otra
            $eliminada = $usuario ? null : $this->eliminadaCon($cedula);
            if ($eliminada && ! User::mismoApellido($eliminada->primer_apellido, $this->input('primer_apellido'))) {
                $validator->errors()->add('cedula', 'Esta cédula fue de otra persona, con otro apellido, que se eliminó: revisa la cédula.');
            }

            return;
        }

        $yo = $this->user();
        if (! $usuario && ! $yo->alcanza($duena) && $yo->puede('asignaciones.crear') && $yo->puedeVincular($duena)) {
            $validator->errors()->add('cedula', 'Esta persona ya está registrada: trabaja en otra operación. Si es ella, asígnala a la tuya en vez de registrarla otra vez.');
            $validator->errors()->add('cedula_registrada', 'vincular');

            return;
        }

        $validator->errors()->add('cedula', self::CEDULA_REPETIDA);
    }

    /**
     * Quien gestiona solo una parte de lo que hace la persona (trabaja también en otra empresa, otra sede o líneas de
     * otra persona) corrige sus datos de contacto, su foto y su ARL, pero no lo que vale en todas partes: su rol, su
     * acceso, su contraseña, su cédula ni su correo (con él se recupera la contraseña: cambiarlo daría su cuenta).
     */
    private function soloLoDeSuOperacion(Validator $validator, User $usuario): void
    {
        $aviso = fn (string $que) => "{$usuario->name} también trabaja donde no gestionas: {$que} lo cambia quien gestiona todas sus operaciones.";

        if ($this->integer('rol_id') !== $usuario->rol_id) {
            $validator->errors()->add('rol_id', $aviso('su rol'));
        }
        if ($this->boolean('acceso') !== (bool) $usuario->acceso) {
            $validator->errors()->add('acceso', $aviso('su acceso a la plataforma'));
        }
        if (($this->input('cedula') ?: null) !== ($usuario->cedula ?: null)) {
            $validator->errors()->add('cedula', $aviso('su cédula'));
        }
        if (($this->input('email') ?: null) !== ($usuario->email ? mb_strtolower($usuario->email) : null)) {
            $validator->errors()->add('email', $aviso('su correo'));
        }
        if (filled($this->input('password')) || $this->boolean('restablecer')) {
            $validator->errors()->add('password', $aviso('su contraseña'));
        }
    }

    /**
     * Reingreso: al registrar a alguien con la cédula de una persona eliminada (la última, si hubo varias), vuelve esa
     * misma persona con su historia en vez de crear otra. Solo al crear y si nadie vigente tiene la cédula.
     */
    public function eliminada(): ?User
    {
        $cedula = $this->validated('cedula');
        if ($this->route('usuario') || blank($cedula) || User::where('cedula', $cedula)->exists()) {
            return null;
        }

        return $this->eliminadaCon($cedula);
    }

    private function eliminadaCon(string $cedula): ?User
    {
        return User::onlyTrashed()->where('cedula', $cedula)->latest('deleted_at')->first();
    }

    public function messages(): array
    {
        return [
            'rol_id.required' => 'Elige el rol.',
            'cargo.required' => 'Escribe el cargo: va en el carnet.',
            'rh.in' => 'Elige el RH de la lista.',
            'email.required' => 'Escribe el correo o la cédula: con uno de los dos entra a la plataforma.',
            'email.unique' => self::CORREO_REPETIDO,
            'cedula.required' => 'Escribe su cédula: con ella no se registra dos veces a la misma persona.',
            'cedula.required_unless' => 'Escribe la cédula: sin acceso a la plataforma, es la que identifica a la persona.',
            'password.required' => 'Escribe la contraseña con la que entrará (o su cédula, que sería la inicial).',
            'telefono.regex' => 'Escribe un teléfono válido (solo números, espacios y +).',
            'fecha_nacimiento.before' => 'Revisa la fecha de nacimiento: debe tener al menos 14 años.',
            'fecha_ingreso.before_or_equal' => 'La fecha de ingreso no puede ser tan adelante.',
            'cedula.regex' => 'Escribe solo los números de la cédula (entre 5 y 12).',
            'foto.image' => 'La foto debe ser una imagen JPG, PNG o WebP.',
            'foto.mimes' => 'La foto debe ser una imagen JPG, PNG o WebP.',
            'foto.max' => 'La foto no puede pesar más de 8 MB.',
            'foto.uploaded' => 'No se pudo subir la foto. Intenta con una más liviana.',
            'arl.mimes' => 'La ARL debe ser un PDF o una imagen JPG, PNG o WebP.',
            'arl.max' => 'El archivo de la ARL no puede pesar más de 10 MB.',
            'arl.uploaded' => 'No se pudo subir la ARL. Intenta con un archivo más liviano.',
        ];
    }

    public function attributes(): array
    {
        return ['nombres' => 'los nombres', 'primer_apellido' => 'el primer apellido', 'segundo_apellido' => 'el segundo apellido', 'email' => 'el correo', 'rol_id' => 'el rol', 'password' => 'la contraseña', 'cedula' => 'la cédula', 'cargo' => 'el cargo', 'rh' => 'el RH', 'eps' => 'la EPS', 'arl_entidad' => 'la ARL', 'foto' => 'la foto', 'arl' => 'el certificado de ARL', 'acceso' => 'el acceso', 'telefono' => 'el teléfono', 'ciudad' => 'la ciudad', 'fecha_nacimiento' => 'la fecha de nacimiento', 'fecha_ingreso' => 'la fecha de ingreso'];
    }

    /**
     * @return array<string, mixed> Datos listos para guardar; sin contraseña si se dejó en blanco al editar. Sin acceso,
     *                              la contraseña se borra: si después se le da acceso, se le asigna una nueva.
     */
    public function datos(): array
    {
        $datos = $this->validated();
        $acceso = (bool) $datos['acceso'];

        $guardar = [
            'nombres' => $datos['nombres'],
            'primer_apellido' => $datos['primer_apellido'],
            'segundo_apellido' => $datos['segundo_apellido'] ?? null,
            'cedula' => $datos['cedula'] ?? null,
            'cargo' => $datos['cargo'],
            'rh' => $datos['rh'] ?? null,
            'eps' => $datos['eps'] ?? null,
            'arl_entidad' => $datos['arl_entidad'] ?? null,
            'acceso' => $acceso,
            'email' => $datos['email'] ?? null,
            'telefono' => $datos['telefono'] ?? null,
            'ciudad' => $datos['ciudad'] ?? null,
            'fecha_nacimiento' => $datos['fecha_nacimiento'] ?? null,
            'fecha_ingreso' => $datos['fecha_ingreso'] ?? null,
            // El nivel de acceso sale del rol (lo pone el modelo al guardar)
            'rol_id' => (int) $datos['rol_id'],
        ];

        /** @var User|null $usuario */
        $usuario = $this->route('usuario');
        // Quien gestiona solo una parte de lo que hace la persona no toca su contraseña ni su código inicial (ni le
        // genera uno: lo vería en el aviso y entraría a su cuenta)
        if ($usuario && $usuario->trabajaDondeNoGestiona($this->user())) {
            return $guardar;
        }
        if (! $acceso) {
            $guardar['password'] = null;
            $guardar['debe_cambiar_contrasena'] = false;
        } elseif (filled($datos['password'] ?? null)) {
            $guardar['password'] = $datos['password'];
            $guardar['debe_cambiar_contrasena'] = false;
        } elseif (($datos['restablecer'] ?? false) || blank($usuario?->password)) {
            // Contraseña inicial: un código al azar que se le entrega; con él entra y crea la suya
            $guardar = [...$guardar, ...User::contrasenaInicial()];
        }

        return $guardar;
    }
}
