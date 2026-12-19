<?php

namespace Tests\Feature\Admin;

use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AdminTranslationsTest extends TestCase
{
    private const KEYS = [
        'El registro de nuevas cuentas está cerrado temporalmente.',
        'Este job usa una conexión de cola que no se puede reencolar desde Admin. No se ha movido.',
        'Error al reintentar los jobs. No se ha movido ninguno.',
        'Ningún job usa una conexión de cola que se pueda reencolar desde Admin.',
        'La organización padre debe ser una Denominación de Origen.',
        'Una organización no puede ser su propia padre.',
        'La provincia seleccionada no existe.',
        'El usuario seleccionado no existe o no puede ser propietario de parcelas.',
        'El comando terminó con errores (código :code).',
        'El mínimo permitido es :min caracteres.',
        'El código SIGPAC no existe o tiene parcelas asociadas.',
        'El responsable debe ser un administrador.',
        'Estado no válido.',
        'No se puede fusionar una cuenta consigo misma.',
        'La fecha de fin de beta no es válida.',
        'La fecha de fin de beta ya ha pasado. Indica una fecha futura.',
        'La contraseña debe tener al menos :min caracteres.',
        'No puedes quitar el rol de administrador.',
        'Mínimo :min caracteres',
        'Mayúsculas y minúsculas',
        'Al menos un símbolo',
        'Ver historial',
        'Eliminar todos',
        'Búsqueda global',
        'Estado de contacto',
        'Tipo de organización',
        'Editar organización :name',
        'Eliminar organización :name',
        'Reasignar viticultor de :name',
        'Si se desactiva, no se pueden crear cuentas nuevas desde el registro público, la API ni Google/Apple. Las invitaciones, la activación de cuentas pre-creadas y las altas hechas por administradores siguen funcionando',
        'No operativo todavía',
        'Reservado: guardar este ajuste todavía no activa ninguna página de mantenimiento ni bloquea el acceso.',
        'Beta vencida',
        'esta fecha ya ha pasado. Puedes conservarla, pero al activar beta a un usuario se exigirá una fecha futura.',
        'Beta vigente',
        'Mínimo 8, máximo 32 caracteres',
        'Pendiente de implementación: estos interruptores se guardan pero todavía no activan ni desactivan módulos',
        'Estos ajustes se registran en auditoría pero no tienen efecto sobre los usuarios',
        'Los cambios se guardan en base de datos y se aplican en un máximo de 5 minutos por la caché de ajustes. Los ajustes con etiqueta ámbar se almacenan pero todavía no tienen efecto.',
        'Desactivar usuario',
        'Activar usuario',
        'Más acciones de :name',
        'El registro de nuevas cuentas está cerrado temporalmente. Si te han invitado, puedes activar tu cuenta con el email de la invitación.',
        'Fecha de fin de beta',
        'Seleccionar todos los usuarios de la página',
        'Seleccionar a :name',
    ];

    public static function locales(): array
    {
        return [['es'], ['en'], ['ca'], ['eu'], ['gl']];
    }

    #[DataProvider('locales')]
    public function test_admin_evolution_keys_are_translated_and_keep_their_placeholders(string $locale): void
    {
        $catalog = json_decode(file_get_contents(lang_path("{$locale}.json")), true);

        foreach (self::KEYS as $key) {
            $this->assertArrayHasKey($key, $catalog);
            preg_match_all('/:[a-z]+\b/', $key, $expected);
            foreach ($expected[0] as $placeholder) {
                $this->assertStringContainsString($placeholder, $catalog[$key], "{$locale}: {$key}");
            }
        }
    }
}
