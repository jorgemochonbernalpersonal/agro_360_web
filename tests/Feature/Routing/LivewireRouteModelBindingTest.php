<?php

namespace Tests\Feature\Routing;

use Illuminate\Contracts\Routing\UrlRoutable;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Reflector;
use Illuminate\Support\Str;
use Livewire\Component;
use ReflectionMethod;
use ReflectionParameter;
use Tests\TestCase;

/**
 * Livewire enlaza cada modelo tipado de `mount()` con el parámetro de la ruta que
 * se llama igual (o su forma snake_case). Si no existe, el contenedor inyecta un
 * modelo vacío sin avisar y la pantalla responde 403 o 404 a todos (BUG-24).
 */
class LivewireRouteModelBindingTest extends TestCase
{
    /**
     * Mismo defecto fuera del alcance de BUG-24, pendiente de autorización.
     * Al corregir una ruta, se quita de esta lista.
     */
    private const KNOWN_PENDING = [
        'producer.digital-notebook.harvest.promote $notebookHarvest',
        'producer.external-grape.edit $grape',
        'producer.label-batches.edit $batch',
        'winery.external-grape.edit $grape',
        'winery.label-batches.edit $batch',
    ];

    public function test_every_model_argument_of_a_livewire_page_has_a_route_parameter_with_its_name(): void
    {
        $checked = 0;
        $mismatches = [];

        foreach (Route::getRoutes()->getRoutes() as $route) {
            $component = $route->getControllerClass();

            if (! $component || ! is_subclass_of($component, Component::class) || ! method_exists($component, 'mount')) {
                continue;
            }

            foreach ((new ReflectionMethod($component, 'mount'))->getParameters() as $argument) {
                if (! $this->isRouteBoundModel($argument)) {
                    continue;
                }

                $checked++;
                $name = $argument->getName();

                if (array_intersect([$name, Str::snake($name)], $route->parameterNames()) === []) {
                    $mismatches[] = ($route->getName() ?? $route->uri())." \${$name}";
                }
            }
        }

        sort($mismatches);

        $this->assertGreaterThan(100, $checked, 'El barrido no encontró los componentes con modelo en mount().');
        $this->assertSame(
            self::KNOWN_PENDING,
            $mismatches,
            'Renombra el parámetro de la ruta para que coincida con el argumento de mount(). '
            .'Si has corregido una ruta pendiente, quítala de KNOWN_PENDING.'
        );
    }

    private function isRouteBoundModel(ReflectionParameter $argument): bool
    {
        $class = Reflector::getParameterClassName($argument);

        return $class !== null
            && is_a($class, UrlRoutable::class, true)
            && ! $argument->isDefaultValueAvailable();
    }
}
