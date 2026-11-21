<?php

namespace Tests\Feature\Winery\Wines;

use App\Models\User;
use App\Models\Wine;
use App\Models\WineProcessDetail;
use DOMDocument;
use DOMXPath;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\WineryTestCase;
use Tests\ReadsFormActions;

/**
 * La edición de un vino (Bodega y Productor comparten componente y vista) ofrece «Añadir operación»
 * en la cabecera de «Historial de operaciones»: es el único enlace a la pantalla que registra una
 * operación del vino (wines.process.create).
 *
 * Antes se pasaba como slot «extra» a x-agro.form-actions, que no pinta slots: el enlace nunca
 * llegó a verse y a esa pantalla solo se llegaba escribiendo la URL.
 *
 * Quien puede abrir la edición puede abrir esa pantalla (misma Policy `update` y mismos middlewares
 * de acceso de la ruta), así que la acción no necesita una comprobación propia: estas pruebas fijan
 * que la ven los dos roles con acceso y nadie más.
 */
class AddOperationActionTest extends WineryTestCase
{
    use ReadsFormActions;

    private const LINK_TEXT = 'Añadir operación';

    private const HISTORY_TITLE = 'Historial de operaciones';

    private const LOCALES = ['es', 'en', 'ca', 'eu', 'gl'];

    /**
     * @return array<string, array{0: string}>
     */
    public static function roles(): array
    {
        return [
            'bodega' => ['winery'],
            'productor' => ['producer'],
        ];
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function locales(): iterable
    {
        foreach (self::LOCALES as $locale) {
            yield $locale => [$locale];
        }
    }

    /**
     * Rol de quien visita, a quién pertenece el vino ('mine' o 'other'), atributos que lo dejan sin
     * acceso y respuesta esperada. La Bodega siempre tiene el módulo de vinos en su plan (el plan
     * «free» incluye wine_process): solo lo pierde si su DO no lo habilita. El Productor necesita un
     * plan con financial_stats.
     *
     * @return array<string, array{0: string, 1: string, 2: array<string, mixed>, 3: int}>
     */
    public static function deniedVisits(): array
    {
        return [
            'bodega · vino de otra bodega' => ['winery', 'other', [], 403],
            'productor · vino de otro productor' => ['producer', 'other', [], 403],
            'viticultor · sin acceso a los vinos de bodega' => ['viticulturist', 'mine', [], 403],
            'bodega · módulo de vinos no habilitado por su DO' => ['winery', 'mine', ['abilities_configured' => true], 403],
            'productor · sin plan' => ['producer', 'mine', ['is_beta_user' => false, 'beta_access_granted' => false], 302],
        ];
    }

    #[DataProvider('roles')]
    public function test_the_history_header_offers_to_add_an_operation(string $role): void
    {
        $user = $this->makeUser($role);
        $wine = $this->makeWine($user);
        $this->makeProcess($wine);

        $response = $this->editPage($user, $wine)->assertOk();
        $url = route("{$role}.wines.process.create", $wine);

        $this->assertAddOperationInHistoryHeader($response->getContent(), $url);
        $response->assertSee(WineProcessDetail::processTypeOptions()['fermentation']);
        $response->assertDontSee('Sin operaciones registradas');

        $this->get($url)->assertOk()->assertSee(__('Nueva Operación').' — '.$wine->name);
    }

    #[DataProvider('roles')]
    public function test_the_history_header_offers_it_even_when_the_wine_has_no_operations(string $role): void
    {
        $user = $this->makeUser($role);
        $wine = $this->makeWine($user);

        $response = $this->editPage($user, $wine)->assertOk();

        $this->assertAddOperationInHistoryHeader($response->getContent(), route("{$role}.wines.process.create", $wine));
        $response->assertSee('Sin operaciones registradas');
    }

    #[DataProvider('roles')]
    public function test_the_link_points_to_the_wine_being_edited(string $role): void
    {
        $user = $this->makeUser($role);
        $other = $this->makeWine($user, 'Otro vino del mismo dueño');
        $wine = $this->makeWine($user, 'Vino que se edita');

        $html = $this->editPage($user, $wine)->assertOk()->getContent();

        $this->assertAddOperationInHistoryHeader($html, route("{$role}.wines.process.create", $wine));
        $this->assertStringNotContainsString(route("{$role}.wines.process.create", $other), $html);
    }

    #[DataProvider('roles')]
    public function test_the_edit_form_keeps_its_save_and_cancel_buttons(string $role): void
    {
        $user = $this->makeUser($role);
        $wine = $this->makeWine($user);

        $html = $this->editPage($user, $wine)->assertOk()->getContent();

        $this->assertFormActions($html, route("{$role}.wines.index"), 'Actualizar vino');
    }

    #[DataProvider('locales')]
    public function test_the_link_text_follows_the_language_of_the_user(string $locale): void
    {
        $translations = json_decode((string) file_get_contents(lang_path("{$locale}.json")), true);
        $user = $this->makeUser('winery');
        $wine = $this->makeWine($user);

        $html = $this->editPage($user, $wine, $locale)->assertOk()->getContent();

        $link = $this->xpath($html)->query('//a[@href="'.route('winery.wines.process.create', $wine).'"]')->item(0);

        $this->assertSame($translations[self::LINK_TEXT] ?? null, $this->text($link?->textContent));

        if ($locale !== 'es') {
            $this->assertNotSame(self::LINK_TEXT, $this->text($link?->textContent), 'La traducción es el texto en español.');
        }
    }

    /**
     * @param array<string, mixed> $attributes
     */
    #[DataProvider('deniedVisits')]
    public function test_nobody_who_cannot_open_the_edit_page_gets_the_link(string $role, string $owner, array $attributes, int $status): void
    {
        $routeRole = $role === 'producer' ? 'producer' : 'winery';
        $visitor = $this->makeUser($role, $attributes);
        $wine = $this->makeWine($owner === 'mine' ? $visitor : $this->makeUser($role));
        $url = route("{$routeRole}.wines.process.create", $wine);

        $response = $this->actingAs($visitor)->get(route("{$routeRole}.wines.edit", $wine));

        $response->assertStatus($status);
        $this->assertStringNotContainsString($url, (string) $response->getContent());
        // La pantalla de destino aplica el mismo control de acceso: no hay a quién ocultarle un enlace que sí pueda abrir.
        $this->get($url)->assertStatus($status);
    }

    private function assertAddOperationInHistoryHeader(string $html, string $url): void
    {
        $xpath = $this->xpath($html);
        $links = $xpath->query('//a[@href="'.$url.'"]');

        $this->assertCount(1, $links, "Se esperaba un único enlace a {$url}.");
        $this->assertSame(self::LINK_TEXT, $this->text($links->item(0)->textContent));
        $this->assertSame(0, $xpath->query('ancestor::form', $links->item(0))->length, 'El enlace no debe estar dentro del formulario.');

        // El contenedor más cercano al título que también contiene el enlace es la cabecera: solo lleva el título y la acción.
        $header = $xpath->query('//h3[normalize-space(.)="'.self::HISTORY_TITLE.'"]/ancestor::*[.//a[@href="'.$url.'"]][1]');

        $this->assertCount(1, $header, 'El enlace no está en la cabecera de «'.self::HISTORY_TITLE.'».');
        $this->assertSame(self::HISTORY_TITLE.' '.self::LINK_TEXT, $this->text($header->item(0)->textContent));
    }

    private function editPage(User $user, Wine $wine, string $locale = 'es'): TestResponse
    {
        $routeRole = $user->role === 'producer' ? 'producer' : 'winery';

        return $this->actingAs($user)
            ->withSession(['locale' => $locale])
            ->get(route("{$routeRole}.wines.edit", $wine));
    }

    /**
     * Por defecto con plan activo (beta sin caducidad); $attributes lo sustituye.
     *
     * @param array<string, mixed> $attributes
     */
    private function makeUser(string $role, array $attributes = []): User
    {
        return User::factory()->create([
            'role' => $role,
            'email_verified_at' => now(),
            'is_beta_user' => true,
            'beta_ends_at' => null,
            'beta_access_granted' => true,
            ...$attributes,
        ]);
    }

    private function makeWine(User $owner, string $name = 'Tinto de prueba'): Wine
    {
        return Wine::create([
            'user_id' => $owner->id,
            'name' => $name,
            'wine_type' => 'red',
            'status' => 'in_progress',
        ]);
    }

    private function makeProcess(Wine $wine): WineProcessDetail
    {
        return WineProcessDetail::create([
            'wine_id' => $wine->id,
            'process_type' => 'fermentation',
            'start_date' => now()->toDateString(),
            'created_by' => $wine->user_id,
        ]);
    }

    private function xpath(string $html): DOMXPath
    {
        $previous = libxml_use_internal_errors(true);

        $document = new DOMDocument;
        $document->loadHTML('<?xml encoding="utf-8"?>'.$html);

        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return new DOMXPath($document);
    }

    private function text(?string $text): string
    {
        return trim((string) preg_replace('/\s+/', ' ', (string) $text));
    }
}
