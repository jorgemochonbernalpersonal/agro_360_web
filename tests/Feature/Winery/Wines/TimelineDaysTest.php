<?php

namespace Tests\Feature\Winery\Wines;

use App\Livewire\Winery\Wines\Timeline;
use App\Models\User;
use App\Models\Wine;
use App\Models\WineProcessDetail;
use Carbon\Carbon;
use DOMDocument;
use DOMXPath;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\WineryTestCase;

/**
 * Timeline de vinos (Bodega y Productor comparten componente y vista). «Días total» cuenta los
 * días completos de 24 h desde que se creó el vino (created_at es DATETIME) y «días en fase», los
 * días naturales desde el inicio de la fase en curso (start_date es DATE). La fase en curso es la
 * última cuyo inicio ya ha llegado (hoy o antes): una fase con inicio futuro está programada, no
 * es la actual ni da días en fase. Sin ninguna fase registrada, los días en fase son los días
 * total; con solo fases programadas, o sin fecha de creación, se muestra «—». Ninguno sale
 * negativo. Los textos que la cronología añade para las fases sin iniciar y programadas existen
 * en los cinco idiomas.
 *
 * Reloj fijo: 20/11/2026 a mediodía.
 */
class TimelineDaysTest extends WineryTestCase
{
    private const ROLES = ['bodega' => 'winery', 'productor' => 'producer'];

    /**
     * Tipo de la fase según su posición en la lista de días: la primera se crea la primera.
     */
    private const PHASES = ['racking', 'fermentation'];

    /**
     * Horas desde que se creó el vino y días desde el inicio de cada fase registrada
     * => días total y días en fase que debe mostrar.
     */
    private const AGES = [
        'creado hace 10 días y fase iniciada hace 5' => [24 * 10, [5], 10, 5],
        'creado hace 45 días, sin fase registrada' => [24 * 45, [], 45, 45],
        'creado y fase iniciada hoy' => [0, [0], 0, 0],
        'creado hace 400 días y fase iniciada hace 30' => [24 * 400, [30], 400, 30],
        'creado hace 9 días y 18 horas: solo cuentan los completos' => [24 * 9 + 18, [], 9, 9],
        'varias fases: cuenta desde la de inicio más reciente' => [24 * 60, [5, 30], 60, 5],
    ];

    /**
     * Vino creado hace 45 días con las fases que se indican, en el orden en que se registran:
     * [tipo, días desde hoy] (negativo: ya empezó; 0: hoy; positivo: programada).
     * Lo que debe mostrar la tarjeta: phase = «Fase actual»; inPhase = días en fase;
     * steps = estado de cada punto por orden de inicio; current = punto resaltado;
     * next = próxima fase programada.
     */
    private const SCENARIOS = [
        'vino sin procesos' => [
            'phases' => [],
            'phase' => 'Sin proceso registrado',
            'inPhase' => '45',
            'steps' => [],
            'current' => null,
            'next' => null,
        ],
        'fase iniciada hoy' => [
            'phases' => [['fermentation', 0]],
            'phase' => 'Fermentación alcohólica',
            'inPhase' => '0',
            'steps' => ['current'],
            'current' => 'Fermentación alcohólica',
            'next' => null,
        ],
        'fase iniciada hace 7 días' => [
            'phases' => [['fermentation', -7]],
            'phase' => 'Fermentación alcohólica',
            'inPhase' => '7',
            'steps' => ['current'],
            'current' => 'Fermentación alcohólica',
            'next' => null,
        ],
        'una fase programada dentro de 5 días' => [
            'phases' => [['racking', 5]],
            'phase' => 'Sin fase iniciada',
            'inPhase' => '—',
            'steps' => ['scheduled'],
            'current' => null,
            'next' => 'Trasiego · 25/11',
        ],
        'una fase pasada y otra programada' => [
            'phases' => [['fermentation', -10], ['racking', 5]],
            'phase' => 'Fermentación alcohólica',
            'inPhase' => '10',
            'steps' => ['current', 'scheduled'],
            'current' => 'Fermentación alcohólica',
            'next' => 'Trasiego · 25/11',
        ],
        'varias fases pasadas y programadas, registradas sin orden' => [
            'phases' => [['bottling', 10], ['fermentation', -30], ['racking', 3], ['aging', 0], ['malolactic', -20]],
            'phase' => 'Crianza',
            'inPhase' => '0',
            'steps' => ['done', 'done', 'current', 'scheduled', 'scheduled'],
            'current' => 'Crianza',
            'next' => 'Trasiego · 23/11',
        ],
        'todas las fases programadas' => [
            'phases' => [['aging', 12], ['racking', 5]],
            'phase' => 'Sin fase iniciada',
            'inPhase' => '—',
            'steps' => ['scheduled', 'scheduled'],
            'current' => null,
            'next' => 'Trasiego · 25/11',
        ],
        'varias fases pasadas' => [
            'phases' => [['fermentation', -30], ['malolactic', -20], ['racking', -10]],
            'phase' => 'Trasiego',
            'inPhase' => '10',
            'steps' => ['done', 'done', 'current'],
            'current' => 'Trasiego',
            'next' => null,
        ],
    ];

    /**
     * Vino sin fecha de creación: fases => fase actual, días en fase y días total que debe mostrar.
     */
    private const WITHOUT_CREATION_DATE = [
        'sin procesos' => [[], 'Sin proceso registrado', '—', '—'],
        'con una fase iniciada hace 3 días' => [[['fermentation', -3]], 'Fermentación alcohólica', '3', '—'],
        'con solo una fase programada' => [[['racking', 5]], 'Sin fase iniciada', '—', '—'],
    ];

    /**
     * Textos que la cronología muestra para una fase sin iniciar («Sin fase iniciada»), la línea
     * de la próxima fase y el estado de un punto programado.
     */
    private const TIMELINE_TEXTS = ['Sin fase iniciada', 'Próxima', 'Programada'];

    private const LOCALES = ['es', 'en', 'ca', 'eu', 'gl'];

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-11-20 12:00:00');
        $this->app->setLocale('es');
    }

    /**
     * @return iterable<string, array{0: string, 1: int, 2: list<int>, 3: int, 4: int}>
     */
    public static function ages(): iterable
    {
        foreach (self::ROLES as $roleName => $role) {
            foreach (self::AGES as $case => [$createdHoursAgo, $phasesDaysAgo, $total, $inPhase]) {
                yield "{$roleName}: {$case}" => [$role, $createdHoursAgo, $phasesDaysAgo, $total, $inPhase];
            }
        }
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function times(): iterable
    {
        foreach (['00:00:01', '08:30:00', '12:00:00', '23:59:59'] as $time) {
            yield "a las {$time}" => [$time];
        }
    }

    /**
     * @return iterable<string, array{0: string, 1: array<string, mixed>}>
     */
    public static function scenarios(): iterable
    {
        foreach (self::ROLES as $roleName => $role) {
            foreach (self::SCENARIOS as $case => $scenario) {
                yield "{$roleName}: {$case}" => [$role, $scenario];
            }
        }
    }

    /**
     * @return iterable<string, array{0: string, 1: list<array{0: string, 1: int}>, 2: string, 3: string, 4: string}>
     */
    public static function withoutCreationDate(): iterable
    {
        foreach (self::ROLES as $roleName => $role) {
            foreach (self::WITHOUT_CREATION_DATE as $case => [$phases, $phase, $inPhase, $total]) {
                yield "{$roleName}: {$case}" => [$role, $phases, $phase, $inPhase, $total];
            }
        }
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
     * @param list<int> $phasesDaysAgo
     */
    #[DataProvider('ages')]
    public function test_elapsed_days_are_shown_positive_and_whole(string $role, int $createdHoursAgo, array $phasesDaysAgo, int $expectedTotal, int $expectedInPhase): void
    {
        $html = $this->timelineHtml($role, Carbon::now()->subHours($createdHoursAgo), $phasesDaysAgo);

        $this->assertSame(
            ['días en fase' => (string) $expectedInPhase, 'días total' => (string) $expectedTotal],
            $this->shownDays($html)
        );
    }

    #[DataProvider('times')]
    public function test_the_days_do_not_change_during_the_day(string $time): void
    {
        Carbon::setTestNow('2026-11-20 '.$time);

        $html = $this->timelineHtml('winery', Carbon::now()->subDays(10), [5]);

        $this->assertSame(['días en fase' => '5', 'días total' => '10'], $this->shownDays($html));
    }

    /**
     * @param array<string, mixed> $scenario
     */
    #[DataProvider('scenarios')]
    public function test_the_card_shows_the_phase_in_progress_and_its_days(string $role, array $scenario): void
    {
        $html = $this->renderTimeline($role, Carbon::now()->subDays(45), $scenario['phases']);

        $this->assertSame(
            ['fase actual' => $scenario['phase'], 'días en fase' => $scenario['inPhase'], 'días total' => '45'],
            ['fase actual' => $this->currentPhaseLabel($html)] + $this->shownDays($html)
        );
    }

    /**
     * @param array<string, mixed> $scenario
     */
    #[DataProvider('scenarios')]
    public function test_the_steps_tell_done_current_and_scheduled_phases_apart(string $role, array $scenario): void
    {
        $html = $this->renderTimeline($role, Carbon::now()->subDays(45), $scenario['phases']);

        $this->assertSame(
            ['puntos' => $scenario['steps'], 'resaltado' => $scenario['current'], 'próxima' => $scenario['next']],
            ['puntos' => array_column($this->steps($html), 'state'), 'resaltado' => $this->highlightedStep($html), 'próxima' => $this->nextPhase($html)]
        );
    }

    public function test_each_step_state_has_its_own_look_and_scheduled_steps_show_their_date(): void
    {
        $steps = $this->steps($this->renderTimeline('winery', Carbon::now()->subDays(45), [
            ['bottling', 10], ['fermentation', -30], ['racking', 3], ['aging', 0], ['malolactic', -20],
        ]));

        $looks = [];

        foreach ($steps as $step) {
            $looks[$step['state']][$step['class']] = true;

            $this->assertSame($step['state'] === 'current', str_contains($step['class'], 'ring-2'), "Solo el punto en curso va resaltado ({$step['state']})");
        }

        $this->assertSame(['done' => 1, 'current' => 1, 'scheduled' => 1], array_map('count', $looks), 'Cada estado usa un único aspecto');
        $this->assertCount(3, array_unique(array_map('array_key_first', $looks)), 'Los tres estados se ven distintos');

        $scheduled = fn (array $step): bool => $step['state'] === 'scheduled';

        $this->assertSame(
            ['Trasiego · Programada 23/11', 'Embotellado · Programada 30/11'],
            array_column(array_filter($steps, $scheduled), 'title')
        );
        $this->assertSame(
            ['Fermentación alcohólica', 'Fermentación maloláctica', 'Crianza'],
            array_column(array_filter($steps, fn (array $step): bool => ! $scheduled($step)), 'title')
        );
    }

    #[DataProvider('times')]
    public function test_a_phase_that_starts_today_is_in_progress_at_any_time_of_the_day(string $time): void
    {
        Carbon::setTestNow('2026-11-20 '.$time);

        $html = $this->renderTimeline('winery', Carbon::now()->subDays(45), [['aging', 0], ['racking', 1]]);

        $this->assertSame(
            ['fase actual' => 'Crianza', 'días en fase' => '0', 'puntos' => ['current', 'scheduled'], 'próxima' => 'Trasiego · 21/11'],
            [
                'fase actual' => $this->currentPhaseLabel($html),
                'días en fase' => $this->shownDays($html)['días en fase'],
                'puntos' => array_column($this->steps($html), 'state'),
                'próxima' => $this->nextPhase($html),
            ]
        );
    }

    /**
     * @param list<array{0: string, 1: int}> $phases
     */
    #[DataProvider('withoutCreationDate')]
    public function test_a_wine_without_creation_date_shows_unavailable_days_instead_of_failing(string $role, array $phases, string $phase, string $inPhase, string $total): void
    {
        $html = $this->renderTimeline($role, null, $phases);

        $this->assertSame(
            ['fase actual' => $phase, 'días en fase' => $inPhase, 'días total' => $total],
            ['fase actual' => $this->currentPhaseLabel($html)] + $this->shownDays($html)
        );
    }

    #[DataProvider('locales')]
    public function test_the_texts_added_to_the_timeline_are_translated_in_every_language(string $locale): void
    {
        $translations = json_decode((string) file_get_contents(lang_path("{$locale}.json")), true);
        $this->app->setLocale($locale);

        $html = $this->renderTimeline('winery', Carbon::now()->subDays(45), [['racking', 5]]);

        $this->assertSame(
            [
                'sin clave en el JSON' => [],
                'fase actual' => $translations['Sin fase iniciada'] ?? null,
                'etiqueta de la próxima' => $translations['Próxima'] ?? null,
                'estado del punto' => $translations['Programada'] ?? null,
            ],
            [
                'sin clave en el JSON' => array_values(array_diff(self::TIMELINE_TEXTS, array_keys($translations))),
                'fase actual' => $this->currentPhaseLabel($html),
                'etiqueta de la próxima' => strstr((string) $this->nextPhaseLine($html), ':', true) ?: null,
                'estado del punto' => preg_match('/ · (.+) 25\/11$/u', $this->steps($html)[0]['title'], $matches) ? $matches[1] : null,
            ]
        );
    }

    /**
     * @param list<int> $phasesDaysAgo
     */
    private function timelineHtml(string $role, Carbon $createdAt, array $phasesDaysAgo): string
    {
        $phases = [];

        foreach ($phasesDaysAgo as $position => $daysAgo) {
            $phases[] = [self::PHASES[$position], -$daysAgo];
        }

        return $this->renderTimeline($role, $createdAt, $phases);
    }

    /**
     * @param list<array{0: string, 1: int}> $phases [tipo, días desde hoy], en el orden en que se registran
     */
    private function renderTimeline(string $role, ?Carbon $createdAt, array $phases): string
    {
        $user = User::factory()->create([
            'role' => $role,
            'email_verified_at' => now(),
            'is_beta_user' => true,
            'beta_ends_at' => null,
            'beta_access_granted' => true,
        ]);

        $wine = Wine::create([
            'user_id' => $user->id,
            'name' => 'Tinto de prueba',
            'vintage' => 2025,
            'wine_type' => 'red',
            'status' => 'in_progress',
        ]);
        DB::table('wines')->where('id', $wine->id)->update(['created_at' => $createdAt]);

        foreach ($phases as [$type, $daysFromToday]) {
            WineProcessDetail::create([
                'wine_id' => $wine->id,
                'process_type' => $type,
                'start_date' => Carbon::today()->addDays($daysFromToday)->toDateString(),
                'created_by' => $user->id,
            ]);
        }

        $this->actingAs($user);

        return Livewire::test(Timeline::class)->assertSee('Tinto de prueba')->html();
    }

    /**
     * Números que la tarjeta del vino muestra encima de las etiquetas «días en fase» y «días total».
     *
     * @return array<string, string|null>
     */
    private function shownDays(string $html): array
    {
        $shown = [];

        foreach (['días en fase', 'días total'] as $label) {
            preg_match('/(\S+)\s*<\/p>\s*<p class="text-zinc-400">'.preg_quote($label, '/').'<\/p>/u', $html, $matches);

            $shown[$label] = $matches[1] ?? null;
        }

        return $shown;
    }

    private function currentPhaseLabel(string $html): ?string
    {
        $label = $this->xpath($html)->query("//span[@class='truncate']")->item(0);

        return $label ? $this->text($label->textContent) : null;
    }

    private function nextPhaseLine(string $html): ?string
    {
        $next = $this->xpath($html)->query('//*[@data-next-phase]')->item(0);

        return $next ? $this->text($next->textContent) : null;
    }

    private function nextPhase(string $html): ?string
    {
        $line = $this->nextPhaseLine($html);

        return $line === null ? null : preg_replace('/^Próxima:\s*/u', '', $line);
    }

    /**
     * Puntos de la mini-línea de pasos de proceso, por orden de aparición.
     *
     * @return list<array{state: string, class: string, title: string}>
     */
    private function steps(string $html): array
    {
        $dots = $this->xpath($html)->query("//div[@title and contains(@class,'w-3') and contains(@class,'h-3') and contains(@class,'rounded-full')]");
        $steps = [];

        foreach ($dots as $dot) {
            $steps[] = [
                'state' => $dot->getAttribute('data-state'),
                'class' => $this->text($dot->getAttribute('class')),
                'title' => $dot->getAttribute('title'),
            ];
        }

        return $steps;
    }

    private function highlightedStep(string $html): ?string
    {
        foreach ($this->steps($html) as $step) {
            if (str_contains($step['class'], 'ring-2')) {
                return $step['title'];
            }
        }

        return null;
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

    private function text(string $text): string
    {
        return trim((string) preg_replace('/\s+/', ' ', $text));
    }
}
